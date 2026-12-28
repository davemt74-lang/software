<?php
declare(strict_types=1);

/** Real multipart uploads, native catalog writes and authenticated artwork retrieval. */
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

function catalog_sync_pixel(int $value):string
{
    $chunk=static fn($k,$s)=>pack('N',strlen($s)).$k.$s.pack('N',crc32($k.$s));
    $file=STONEFELLOW_ROOT.'/pixel'.$value.'.png';
    file_put_contents($file,"\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',1,1,8,2,0,0,0))
        .$chunk('IDAT',gzcompress("\0\0\0".chr($value))).$chunk('IEND',''));
    return $file;
}

function catalog_sync_read(array $fx,array $art,string $file,int $expected=200,?array $headers=null):void
{
    $ch=curl_init($fx['base_url'].substr($art['url'],strlen($fx['canonical_url'])));
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>$headers??['Origin: '.$fx['site']['origin']],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,CURLOPT_PROXY=>'']);
    $data=curl_exec($ch);
    provider_playback_test_equal(curl_getinfo($ch,CURLINFO_RESPONSE_CODE),$expected,'Unexpected artwork access');
    if($expected===200)provider_playback_test_equal(hash('sha256',$data),hash_file('sha256',$file),'Incorrect cover bytes');
}

function catalog_sync_run(array $fx):void
{
    $db=db();$check='provider_playback_test_equal';$site=$fx['site'];
    $base=['site_id'=>$site['site_id'],'origin'=>$site['origin'],'installation_id'=>$fx['installation_id']];
    // Exercise an installed connection from the previous version and the repeat-upgrade path.
    $db->exec('DROP TABLE music_provider_catalog_map_v1');
    $db->exec('ALTER TABLE music_hosting_cards_v1 DROP COLUMN pending_catalog_json');
    $check(music_provider_v1_schema_ready($db),true,'Legacy playback schema must remain usable before upgrade');
    $check(music_provider_catalog_sync_ready($db),false,'Legacy database incorrectly reports mapping support');
    music_provider_v1_install($db);
    music_provider_v1_install($db);
    $check(music_provider_catalog_sync_ready($db),true,'Missing mapping table after upgrade');
    $check(in_array('pending_catalog_json',music_provider_v1_columns($db,'music_hosting_cards_v1'),true),true,'Preview column missing after upgrade');
    $check(music_provider_v1_installation($db)['installation_id'],$base['installation_id'],'Upgrade changed the installation');
    $create=['action'=>'publish.create','grant_id'=>$fx['grant_id'],'confirmed'=>true]+$base;
    $send=static fn(array $body,?string $audio,array $covers=[],int $status=200,?string $code=null)=>
        provider_publish_test_post($fx,$body,$audio,$status,$code,false,null,false,$covers);
    $cover=catalog_sync_pixel(5);$direct=catalog_sync_pixel(80);
    $covers=['album_cover_file'=>$cover];$both=['cover_file'=>$direct]+$covers;
    $album=['source_key'=>hash('sha256','album_key'),'title'=>'Test release','description'=>'A release',
        'release_date'=>'2026-12-25','genre'=>'Folk','type'=>'album','sort_order'=>12,'cover_sha256'=>hash_file('sha256',$cover)];
    $song=static function(int $n)use($album):array{
        $file=provider_publish_test_wav($n+10);
        return ['title'=>'Test '.$n,'artist'=>'Test artist','release'=>$album['title'],'genre'=>'Folk','album'=>$album,
            'track_number'=>$n,'cover_sha256'=>'','description'=>'A song','source_key'=>hash('sha256','source'.$n),
            'revision'=>hash('sha256','rev'.$n),'extension'=>'wav','size'=>filesize($file),'duration_ms'=>($n+10)*1000,
            'sha256'=>hash_file('sha256',$file),'metadata'=>['words_by'=>'Writer','publisher'=>'Publisher','performing_artist'=>'Artist']];
    };
    $a=$song(1);$b=['cover_sha256'=>hash_file('sha256',$direct)]+$song(2);
    $first=$create+['song'=>$a];$second=$create+['song'=>$b];
    $file=provider_publish_test_wav(11);$path=provider_publish_test_wav(12);
    // The previous provider schema can still serve and authorize old clients.
    $db->exec('DROP TABLE music_provider_catalog_map_v1');
    $check($send(['action'=>'publish.status','keys'=>[]]+$base,null)['catalog_sync'],0,'Unupgraded provider advertised sync');
    $send($first,$file,$covers,503,'schema_unavailable');
    music_provider_v1_install($db);
    $check($send(['action'=>'publish.status','keys'=>[]]+$base,null)['catalog_sync'],1,'Upgrade did not enable sync');
    $send($first,$file,[],422,'invalid_artwork');
    $send($first,$file,['album_cover_file'=>$direct],422,'invalid_artwork');
    $send($second,$path,['cover_file'=>$path]+$covers,422,'invalid_artwork');
    $send(['song'=>['album'=>['album_id'=>1]+$album]+$a]+$first,$file,$covers,422,'invalid_metadata');
    $send(['song'=>['album'=>['release_date'=>'2026-02-30']+$album]+$a]+$first,$file,$covers,422,'invalid_metadata');
    $preflight=['action'=>'publish.status','keys'=>[$b['source_key']],'album_key'=>$album['source_key'],
        'album_cover_sha256'=>$album['cover_sha256']]+$base;
    $check($send($preflight,null)['album_cover_ready'],false,'Unmapped album advertised artwork');
    $one=$send($first,$file,$covers)['published'];
    $check($send($preflight,null)['album_cover_ready'],true,'Missing reuse hint');
    $check($send(['album_key'=>hash('sha256','different')]+$preflight,null)['album_cover_ready'],false,'Wrong source matched');
    $check($send(['album_cover_sha256'=>hash_file('sha256',$direct)]+$preflight,null)['album_cover_ready'],false,'Wrong bytes matched');
    $send(['keys'=>[$a['source_key'],$b['source_key']]]+$preflight,null,[],422,'invalid_request');
    $oldArt=music_provider_v1_artwork_for_catalog($db,artist_music_v185_album($db,1,$one['album_id']));
    // Simulate an unavailable cover after a successful preflight and before the next write.
    rename($oldArt['path'],$oldArt['path'].'.held');
    $send($second,$path,['cover_file'=>$direct],422,'invalid_artwork');
    $check($send($preflight,null)['album_cover_ready'],false,'Missing cover reused');
    rename($oldArt['path'].'.held',$oldArt['path']);
    $two=$send($second,$path,['cover_file'=>$direct])['published'];
    music_provider_v1_install($db);
    $check($send($second,$path,$both)['published'],$two,'Upgrade or upload replay changed native identity');
    $check([$one['artwork_source'],$two['artwork_source'],$one['track_number'],$two['track_number']],['album','song',1,2],'Artwork precedence or track order');
    $check($one['album_id'],$two['album_id'],'Tracks did not share a single album');
    $check($one['can_sync']&&$two['can_sync'],true,'Managed song denied sync');
    $native=artist_music_v185_album($db,1,$one['album_id']);
    $check([$native['title'],$native['description'],$native['release_date']],['Test release','A release','2026-12-25'],'Native album details');
    $check((int)$db->query("SELECT COUNT(*) FROM tracks WHERE album_id=".(int)$native['source_album_id'])->fetchColumn(),2,'Player/native album split');
    $check((int)$db->query('SELECT COUNT(*) FROM artist_catalog_photos_v181')->fetchColumn(),2,'Repeated album cover');
    $public=static fn($receipt)=>music_provider_v1_public_recording($db,$site,$receipt['recording_id'],false);
    catalog_sync_read($fx,$public($one)['artwork'],$cover,404);
    $bearer=['Authorization: Bearer '.$fx['credential']];
    catalog_sync_read($fx,$public($one)['artwork'],$cover,200,$bearer);
    catalog_sync_read($fx,$public($two)['album_artwork'],$cover,200,$bearer);
    catalog_sync_read($fx,$public($two)['artwork'],$direct,200,$bearer);
    catalog_sync_read($fx,$public($two)['artwork'],$direct,403,[...$bearer,'Origin: '.$site['origin']]);
    catalog_sync_read($fx,$public($two)['artwork'],$direct,403,[...$bearer,'Cookie: browser=1']);
    $crossSite=['url'=>str_replace($site['site_id'],music_song_metadata_v1_uuid(),$public($two)['artwork']['url'])];
    catalog_sync_read($fx,$crossSite,$direct,404,$bearer);
    catalog_sync_read($fx,$public($one)['artwork'],$cover,404);
    $inventory=$send(['action'=>'publish.inventory','offset'=>0]+$base,null)['items'];
    $match=array_column($inventory,null,'id')[$two['recording_id']];
    $check([$match['album'],$match['album_id'],$match['artist'],$match['track_number'],$match['artwork_source']],
        [$album['title'],$one['album_id'],'Artist',2,'song'],'Status card mapping');
    provider_publish_test_post($fx,['action'=>'selection.update','site_id'=>$site['site_id'],'expected_selection_revision'=>0,
        'request_id'=>music_song_metadata_v1_uuid(),'recording_ids'=>[$one['recording_id'],$two['recording_id']]],null,200,null,true);
    catalog_sync_read($fx,$public($one)['artwork'],$cover);
    catalog_sync_read($fx,$public($two)['artwork'],$direct);
    catalog_sync_read($fx,$public($two)['album_artwork'],$cover);
    $check($public($two)['album_release_date'],'2026-12-25','Import date lost');
    $other=['album'=>['source_key'=>hash('sha256','other'),'title'=>'New release']+$album,
        'release'=>'New release','source_key'=>hash('sha256','third')]+$a;
    $send(['song'=>$other]+$first,$file,$covers,409,'duplicate_audio');
    $check((int)$db->query("SELECT COUNT(*) FROM artist_catalog_albums_v181 WHERE title='New release'")->fetchColumn(),0,'Rejected upload left an album');
    $check(count(glob(STONEFELLOW_ROOT.'/uploads/artist-media/1/photos/*')),2,'Rejected upload retained a cover');

    // No local audio remains accessible to the sender from this point.
    unlink($file);unlink($path);
    $a['title']='Updated title';$a['revision']=hash('sha256','new revision');
    $a['cover_sha256']=hash_file('sha256',$direct);
    unset($a['extension'],$a['size']);
    $sync=['action'=>'publish.sync','recording_id'=>$one['recording_id'],'expected_revision'=>$one['source_revision'],'song'=>$a]+$create;
    $send(['expected_revision'=>hash('sha256','stale')]+$sync,null,$both,409,'publication_conflict');
    $send(['recording_id'=>$two['recording_id']]+$sync,null,$both,409,'publication_conflict');
    $send(['song'=>['sha256'=>hash('sha256','wrong')]+$a]+$sync,null,$both,409,'publication_conflict');
    $updated=$send($sync,null,$both)['published'];
    $check($updated['asset_id'],$one['asset_id'],'Metadata-only sync changed audio');
    $check($public($one)['metadata']['title'],'Updated title','Metadata-only sync failed');
    $check($send($sync,null,$both)['published'],$updated,'Sync replay changed receipt');
    $check($public($one)['metadata_revision'],2,'Replay created another metadata revision');
    catalog_sync_read($fx,$public($one)['artwork'],$direct);
    $a['cover_sha256']='';$a['revision']=hash('sha256','use album');
    $a['album']['cover_sha256']=hash_file('sha256',$new=catalog_sync_pixel(199));
    $sync=['song'=>$a,'expected_revision'=>$updated['source_revision']]+$sync;
    $send($sync,null,['album_cover_file'=>$new],422,'invalid_artwork');
    catalog_sync_read($fx,$public($one)['artwork'],$direct);
    $sync['song']['artwork_action']='inherit';
    $refreshed=$send($sync,null,['album_cover_file'=>$new])['published'];
    $check($refreshed['artwork_source'],'album','Could not restore inheritance');
    catalog_sync_read($fx,$public($one)['artwork'],$new);
    catalog_sync_read($fx,$public($two)['album_artwork'],$new);
    catalog_sync_read($fx,$public($two)['artwork'],$direct);

    $send(['song'=>$song(3)]+$create,provider_publish_test_wav(13),$covers,409,'album_conflict');
    catalog_sync_read($fx,$public($one)['artwork'],$new);

    $legacy=$song(4);unset($legacy['album'],$legacy['track_number'],$legacy['description'],$legacy['cover_sha256']);
    $legacyReceipt=$send(['song'=>$legacy]+$create,provider_publish_test_wav(14))['published'];
    $legacySong=['revision'=>hash('sha256','mapped legacy'),'album'=>$a['album']]+$song(4);
    $legacySync=['song'=>$legacySong,'recording_id'=>$legacyReceipt['recording_id'],'expected_revision'=>$legacyReceipt['source_revision']]+$sync;
    $mapped=$send($legacySync,null)['published'];
    $check([$mapped['album_id'],$mapped['asset_id']],[$one['album_id'],$legacyReceipt['asset_id']],'Legacy upload remapped audio or duplicated album');
    // Existing native release matching is read-only; its first track can link by exact public identity.
    $manager=music_provider_v1_manager($db,1,11);
    $nativeId=music_catalog_write($db,1,$manager,'album','save',['title'=>'Native album','release_date'=>'2026-12-25',
        'description'=>'Keep this native text','visibility'=>'public','is_published'=>1]);
    $nativeSong=['album'=>['source_key'=>hash('sha256','native album'),'title'=>'Native album','cover_sha256'=>'']+$album,
        'release'=>'Native album']+$song(6);
    $nativeReceipt=$send(['song'=>$nativeSong]+$create,provider_publish_test_wav(16))['published'];
    $check($nativeReceipt['album_id'],$nativeId,'Native public match duplicated');
    $check(artist_music_v185_album($db,1,$nativeId)['description'],'Keep this native text','Native release metadata overwritten');
    $nativeSong['album']['cover_sha256']=$album['cover_sha256'];$nativeSong['revision']=hash('sha256','native edit');
    $nativeSync=['song'=>$nativeSong,'recording_id'=>$nativeReceipt['recording_id'],'expected_revision'=>$nativeReceipt['source_revision']]+$sync;
    $send($nativeSync,null,$covers,409,'album_conflict');
    // A release can start coverless and inherit one cover when a subsequent song adds it.
    $empty=['source_key'=>hash('sha256','late art'),'title'=>'Late artwork','cover_sha256'=>'']+$album;
    $initial=$send(['song'=>['album'=>$empty,'release'=>$empty['title']]+$song(7)]+$create,provider_publish_test_wav(17))['published'];
    $check($initial['artwork_source'],'none','Unexpected default artwork');
    $empty['cover_sha256']=$album['cover_sha256'];
    $later=$send(['song'=>['album'=>$empty,'release'=>$empty['title']]+$song(8)]+$create,provider_publish_test_wav(18),$covers)['published'];
    $check($initial['album_id'],$later['album_id'],'Cover addition created an album duplicate');
    $check($public($initial)['artwork_source'],'album','Initial track did not inherit the new cover');
    // Same title, distinct stable keys and album metadata, without an audio duplicate.
    $other=$song(9);
    $other['album']=['source_key'=>hash('sha256','distinct release'),'genre'=>'Blues','type'=>'EP']+$album;
    $other['metadata']+=['music_by'=>'Composer','explicit'=>'yes','iswc'=>'T1234567890','work_title'=>'Original work'];
    $separate=$send(['song'=>$other]+$create,provider_publish_test_wav(19),$covers)['published'];
    $copy=$public($separate);
    $check($separate['album_id']!==$one['album_id'],true,'Same title collapsed two managed album IDs');
    $check([$copy['album_type'],$copy['album_genre'],$copy['genre'],$copy['description']],['EP','Blues','Folk','A song'],
        'Album classification leaked into track metadata');
    $check([$copy['metadata']['iswc'],$copy['metadata']['work_title'],$copy['metadata']['explicit_content'],
        array_column($copy['metadata']['writers'],'role')],['T1234567890','Original work','yes',['Lyrics','Music']],
        'Independent songwriting roles, ISWC or explicit status did not round-trip');
    $repair=$other;
    $repair['revision']=hash('sha256','lost album art');
    $repair['album']['cover_sha256']='';
    $send(['song'=>$repair,'recording_id'=>$separate['recording_id'],'expected_revision'=>$other['revision']]+$sync,
        null,[],422,'invalid_artwork');
    catalog_sync_read($fx,$public($separate)['album_artwork'],$cover,200,$bearer);
    $repair=$other;
    $repair['revision']=hash('sha256','rename');
    $repair['album']['title']=$repair['release']='Retitled release';
    $renamed=$send(['song'=>$repair,'recording_id'=>$separate['recording_id'],'expected_revision'=>$other['revision']]+$sync,
        null,$covers)['published'];
    $check([$renamed['album_id'],$renamed['album']],[$separate['album_id'],'Retitled release'],'Rename duplicated the release');
    $db->prepare("UPDATE artist_catalog_tracks_v181 SET title='Native edit' WHERE id=?")->execute([$one['catalog_track_id']]);
    $send($sync,null,['album_cover_file'=>$new],409,'publication_conflict');
    $db->prepare("UPDATE artist_catalog_albums_v181 SET title='Native album edit' WHERE id=?")->execute([$one['album_id']]);
    $send(['song'=>$song(5)]+$create,provider_publish_test_wav(15),$covers,409,'album_conflict');
    $keys=[$a['source_key'],$b['source_key']];
    $state=$send(['action'=>'publish.status','keys'=>$keys]+$base,null)['publications'];
    $check([$state[$keys[0]]['status'],$state[$keys[0]]['metadata_state'],$state[$keys[0]]['can_sync'],
        $state[$keys[1]]['metadata_state'],$state[$keys[1]]['can_sync']],
        ['published','native_changed',false,'album_changed',false],'Status did not surface a native edit before an attempted write');
}

$process=null;
try{
    $fixture=provider_publish_test_fixture();
    $fixture['base_url']=provider_publish_test_server($process);
    catalog_sync_run($fixture);
    echo "MUSIC_PROVIDER_CATALOG_SYNC_V1=PASS native tracks and album, artwork inheritance, restricted previews, rollback, metadata-only sync, legacy backfill and conflict handling\n";
}finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    music_listening_test_clean_files(STONEFELLOW_ROOT);
}
