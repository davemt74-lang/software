<?php
declare(strict_types=1);
require_once __DIR__.'/music-provider-publishing-grant-v1.php';
require_once __DIR__.'/music-hosting-batches-v1.php';
require_once __DIR__.'/music-catalog.php';
require_once __DIR__.'/music-provider-inventory-v1.php';
require_once __DIR__.'/music-provider-catalog-sync-v1.php';

/** A separate write scope. No browser session, account id or publication target is accepted from the site. */
function music_publish_digest(mixed $value): string {
    if(!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))
        music_provider_v1_error('invalid_request',422,'Check the song identity and revision.');
    return $value;
}

function music_publish_receipts(PDO $pdo,array $site,array $keys): array {
    if(!$keys)return [];
    if(!array_is_list($keys)||count($keys)>250)music_provider_v1_error('invalid_request',422,'Use a page of up to 250 songs.');
    $keys=array_map('music_publish_digest',$keys);
    $in=implode(',',array_fill(0,count($keys),'?'));
    // A native VP3 song attached by matching its audio never gives Stoneward edit access.
    $requestKeys=array_map(static fn($key)=>hash('sha256','stoneward-publish|'.$site['site_id'].'|'.$key),$keys);
    $saved=$pdo->prepare("SELECT request_key,catalog_track_id FROM music_catalog_requests_v1 WHERE workspace_id=? AND request_key IN ($in)");
    $saved->execute([$site['workspace_id'],...$requestKeys]);
    $uploads=$saved->fetchAll(PDO::FETCH_KEY_PAIR);
    $q=$pdo->prepare("SELECT p.*,r.current_asset_id,r.archived_at,t.is_published,t.visibility,t.track_number,song_art.id AS cover_photo_id,b.is_published AS player_published,
        l.id AS album_id,l.title AS album,release_art.id AS album_cover_id,a.sha256 AS current_sha256
        FROM music_provider_publications_v1 p
        LEFT JOIN music_recordings_v1 r ON r.workspace_id=p.workspace_id AND r.recording_id=p.recording_id
        LEFT JOIN music_assets_v1 a ON a.workspace_id=p.workspace_id AND a.recording_id=p.recording_id AND a.asset_id=r.current_asset_id
        LEFT JOIN artist_catalog_tracks_v181 t ON t.workspace_id=p.workspace_id AND t.id=p.catalog_track_id
        LEFT JOIN tracks b ON b.id=t.source_track_id AND b.workspace_id=t.workspace_id AND b.visibility='public'
        LEFT JOIN artist_catalog_photos_v181 song_art ON song_art.workspace_id=t.workspace_id AND song_art.id=t.cover_photo_id
            AND song_art.visibility='public' AND song_art.is_published=1
        LEFT JOIN artist_catalog_albums_v181 l ON l.id=t.album_id AND l.workspace_id=t.workspace_id AND l.visibility='public'
            AND l.is_published=1 AND (l.source_album_id IS NULL OR l.source_album_id=0 OR EXISTS(
                SELECT 1 FROM albums b WHERE b.workspace_id=t.workspace_id AND b.id=l.source_album_id AND b.visibility='public' AND b.is_published=1))
        LEFT JOIN artist_catalog_photos_v181 release_art ON release_art.workspace_id=t.workspace_id AND release_art.id=l.cover_photo_id
            AND release_art.visibility='public' AND release_art.is_published=1
        WHERE p.workspace_id=? AND p.site_id=? AND p.source_key IN ($in)");
    $q->execute([$site['workspace_id'],$site['site_id'],...$keys]);
    $result=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $status=empty($row['player_published'])||empty($row['is_published'])||$row['visibility']!=='public'||$row['archived_at']!==null||!$row['current_asset_id']
            ?'unavailable':($row['current_asset_id']===$row['asset_id']&&$row['current_sha256']===$row['audio_sha256']?'published':'changed');
        $result[$row['source_key']]=['catalog_track_id'=>(int)$row['catalog_track_id'],'recording_id'=>$row['recording_id'],
            'asset_id'=>$row['asset_id'],'source_revision'=>$row['source_revision'],'status'=>$status,
            'can_sync'=>$status==='published'&&(int)($uploads[hash('sha256','stoneward-publish|'.$site['site_id'].'|'.$row['source_key'])]??0)===(int)$row['catalog_track_id'],
            'album_id'=>$status==='published'&&$row['album_id']?(int)$row['album_id']:null,
            'album'=>$status==='published'?(string)$row['album']:'','track_number'=>$status==='published'?(int)$row['track_number']:0,
            'artwork_source'=>$status!=='published'?'none':($row['cover_photo_id']?'song':($row['album_cover_id']?'album':'none')),
            'published_at'=>gmdate('c',intdiv((int)$row['created_ms'],1000))];
    }
    music_publish_compare_native($pdo,$site,$result);
    return $result;
}

/** One bounded query for the selected site. A healthy asset alone does not establish
 * hosted authority. Return only a comparison digest, never a grant or rendition data. */
function music_publish_playback_status(PDO $pdo,array $site,string $installation,?array $page=null): array {
    $scope=$page===null?'':' AND s.recording_id IN ('.(implode(',',array_fill(0,count($page),'?'))?:'NULL').')';
    $q=$pdo->prepare("SELECT r.recording_id,r.catalog_track_id,a.asset_id,a.sha256,a.byte_size,a.stored_path,t.audio_path,
        p.asset_id AS origin_asset,p.audio_sha256,p.source_key,p.catalog_track_id AS published_track,
        h.site_revision,h.asset_id AS hosted_asset,h.proof_json FROM music_provider_selections_v1 s
        JOIN music_recordings_v1 r ON r.recording_id=s.recording_id AND r.workspace_id=? AND r.archived_at IS NULL
        JOIN artist_catalog_tracks_v181 t ON t.id=r.catalog_track_id AND t.workspace_id=r.workspace_id
        JOIN tracks b ON b.id=t.source_track_id AND b.workspace_id=r.workspace_id
        JOIN music_assets_v1 a ON a.recording_id=r.recording_id AND a.workspace_id=r.workspace_id AND a.asset_id=r.current_asset_id
        LEFT JOIN music_provider_publications_v1 p ON p.workspace_id=r.workspace_id AND p.site_id=s.site_id AND p.recording_id=r.recording_id
        LEFT JOIN music_provider_hosted_v1 h ON h.site_id=s.site_id AND h.recording_id=s.recording_id
        WHERE s.site_id=? AND t.visibility='public' AND t.is_published=1 AND b.visibility='public' AND b.is_published=1 $scope");
    $q->execute([$site['workspace_id'],$site['site_id'],...($page??[])]);$ready=[];$available=[];$proofs=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $origin=$row['origin_asset']===null?null:['asset_id'=>$row['origin_asset'],'audio_sha256'=>$row['audio_sha256']];
        if(!music_provider_v1_asset_ready($row,(string)$row['audio_path'],$origin))continue;
        $rid=$row['recording_id'];$available[]=$rid;
        if($row['hosted_asset']!==null){
            $proofs[$rid]=null;
            $proof=json_decode((string)$row['proof_json'],true,12);
            if(!is_array($proof)||(int)$row['site_revision']!==(int)$site['revision']||$row['hosted_asset']!==$row['asset_id']
                ||!$origin||$row['published_track']!==$row['catalog_track_id']||($proof['origin']??$site['origin'])!==$site['origin']
                ||($proof['preview_ready']??false)!==true||!is_int($proof['verified_ms']??null)
                ||empty($proof['renditions']['full'])||empty($proof['renditions']['preview']))continue;
            $identity=['installation_id'=>$installation,'site_id'=>$site['site_id'],'workspace_id'=>(int)$site['workspace_id'],
                'site_revision'=>(int)$site['revision'],'recording_id'=>$rid,'source_key'=>$row['source_key'],
                'asset_id'=>$row['asset_id'],'sha256'=>$row['sha256'],'byte_size'=>(int)$row['byte_size'],'verified_ms'=>$proof['verified_ms']];
            foreach($identity as $field=>$value)if(($proof[$field]??null)!==$value)continue 2;
            $proofs[$rid]=hash('sha256',implode('|',$identity));
        }
        $ready[]=$rid;
    }
    return ['recording_ids'=>$page??music_provider_v1_selection($pdo,$site['site_id']),
        'streamable_ids'=>$ready,'available_ids'=>$available,'hosting_proofs'=>$proofs];
}

function music_publish_streamable_ids(PDO $pdo,array $site): array {
    return music_publish_playback_status($pdo,$site,music_provider_v1_installation($pdo)['installation_id'])['streamable_ids'];
}

function music_publish_summary(PDO $pdo,array $site): array {
    $scope=[$site['workspace_id'],$site['site_id']];
    $query=$pdo->prepare("SELECT COUNT(*) FROM music_provider_publications_v1 p JOIN music_recordings_v1 r
        ON r.workspace_id=p.workspace_id AND r.recording_id=p.recording_id AND r.archived_at IS NULL
        JOIN artist_catalog_tracks_v181 t ON t.workspace_id=p.workspace_id AND t.id=p.catalog_track_id
        WHERE p.workspace_id=? AND p.site_id=? AND t.is_published=1 AND t.visibility='public'");
    $query->execute($scope);
    $published=(int)$query->fetchColumn();
    $q=$pdo->prepare("SELECT COUNT(*) AS starts,COALESCE(SUM(accepted_played_ms),0) AS played,MAX(last_received_ms) AS last_ms
        FROM music_provider_sessions_v1 WHERE workspace_id=? AND site_id=? AND started_ms IS NOT NULL AND listen_class='public_anonymous_unclassified'");
    $q->execute($scope);$row=$q->fetch(PDO::FETCH_ASSOC);
    $selected=music_provider_v1_selection($pdo,$site['site_id']);
    return ['published'=>$published,'selected'=>count($selected),'starts'=>(int)$row['starts'],
        'played_ms'=>(int)$row['played'],'last_playback_ms'=>$row['last_ms']===null?null:(int)$row['last_ms']];
}

function music_publish_song_fields(array $song,string $request): array {
    $read=static fn(string $key,int $max):string=>music_provider_v1_management_text($song[$key]??'',$max,true);
    $title=music_provider_v1_management_text($song['title']??null,190);
    $m=$song['metadata']??null;
    if(!is_array($m)||array_diff(array_keys($m),['performing_artist','words_by','music_by','publisher','language','explicit',
        'release_date','composition_copyright','master_copyright','label','iswc','work_title','recording_version']))music_provider_v1_error('invalid_metadata',422,'Review the song credits.');
    $field=static fn(string $key,int $max=190):string=>music_provider_v1_management_text($m[$key]??'',$max,true);
    $isrc=$read('isrc',40);
    $credits=static fn(string $name,string $role):array=>$name===''?[]:[['name'=>$name,'role'=>$role]];
    $writers=$field('words_by')===$field('music_by')?$credits($field('words_by'),'Words and music'):
        array_merge($credits($field('words_by'),'Lyrics'),$credits($field('music_by'),'Music'));
    $metadata=['isrc'=>$isrc,'isrc_status'=>$isrc===''?'unknown':'provided','writers'=>$writers,
        'performers'=>$credits($field('performing_artist')?:$read('artist',190),'Artist'),
        'publishers'=>$credits($field('publisher'),'Publisher'),'label'=>['name'=>$field('label')],
        'language'=>$field('language',40),'explicit_content'=>$field('explicit',10)?:'unknown',
        'copyright_notice'=>$field('composition_copyright',500),'phonogram_notice'=>$field('master_copyright',500)];
    foreach(['iswc','work_title','recording_version'] as $key)if($field($key)!=='')$metadata[$key]=$field($key);
    if(isset($metadata['iswc']))$metadata['iswc_status']='provided';
    $ms=music_provider_v1_management_integer($song['duration_ms']??null,1,604800000);
    // Older clients send release text only. A native album requires a scoped source key.
    return ['title'=>$title,'genre'=>$read('genre',120),'duration_seconds'=>max(1,(int)round($ms/1000)),
        'description'=>$read('description',2000),'track_number'=>music_provider_v1_management_integer($song['track_number']??0,0,9999),
        'credits'=>implode(' · ',array_filter([$read('release',240),$field('release_date',40)])),
        'visibility'=>'public','is_published'=>1,'request_key'=>$request,'metadata_revision'=>0,'music_metadata'=>$metadata];
}

function music_publish_upload(PDO $pdo,array $site,array $grant,array $song,array $upload,array $fields,?Closure $resolve,string $payload,array &$moved,?array $batch=null): array {
    $workspace=(int)$site['workspace_id'];$key=music_publish_digest($song['source_key']??null);
    $revision=music_publish_digest($song['revision']??null);$sha=music_publish_digest($song['sha256']??null);
    $ext=$song['extension']??null;
    if(!in_array($ext,['mp3','wav'],true))music_provider_v1_error('invalid_audio',422,'Choose a full MP3 or WAV.');
    if(in_array($upload['error']??null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true))
        music_provider_v1_error('upload_too_large',413,'The file exceeds the VP3 upload limit.');
    $path=$upload['tmp_name']??null;
    if(!is_string($path)||!is_uploaded_file($path)||($upload['error']??-1)!==UPLOAD_ERR_OK||
        filesize($path)!==music_provider_v1_management_integer($song['size']??null,44,67108864)||
        !hash_equals($sha,(string)hash_file('sha256',$path)))music_provider_v1_error('invalid_audio',422,'Check the uploaded recording.');
    if(artist_music_v185_protected_file($path))music_provider_v1_error('invalid_audio',422,'Choose an original recording for publication.');
    $upload['name']='listening.'.$ext;
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
    if(!in_array($mime,$ext==='mp3'?['audio/mpeg']:['audio/wav','audio/x-wav','audio/vnd.wave'],true))
        music_provider_v1_error('invalid_audio',422,'The file does not match the stated audio format.');
    $existing=music_publish_receipts($pdo,$site,[$key])[$key]??null;
    if($existing){
        $prior=$pdo->prepare('SELECT audio_sha256 FROM music_provider_publications_v1 WHERE site_id=? AND source_key=?');
        $prior->execute([$site['site_id'],$key]);
        if(in_array($existing['metadata_state']??'',['native_changed','album_changed'],true))music_publish_conflict();
        if($existing['source_revision']!==$revision||$existing['status']!=='published'||$prior->fetchColumn()!==$sha)
            music_provider_v1_error('publication_conflict',409,'Review the existing song in VP3 before making changes.');
        if($payload!==''&&(music_publish_map($pdo,$site,'track',$key)['payload_hash']??'')!==$payload)music_publish_conflict();
        if($batch)music_hosting_batch_repair_v1($pdo,$site,$grant,[
            'grant'=>$grant['grant_id'],'stage'=>'uploaded','id'=>$batch['id'],'count'=>$batch['count'],
            'slots'=>[[$key,$revision,$batch['position']]]]);
        return $existing;
    }
    $commit=static function(int $catalogId)use($pdo,$workspace,$site,$grant,$key,$sha,$revision,$song,$payload,$batch): void {
        $now=music_provider_v1_now();
        $current=music_publish_verify_grant($pdo,$site,$grant);
        $row=music_song_metadata_v1_row($pdo,$workspace,$catalogId,true);
        if(!$row||!$row['current_asset_id']||empty($row['source_track_id']))
            music_provider_v1_error('recording_incomplete',503,'Could not link the recording to the workspace.');
        $dup=$pdo->prepare('SELECT recording_id FROM music_assets_v1 WHERE workspace_id=? AND sha256=? AND recording_id<>? LIMIT 1');
        $dup->execute([$workspace,$sha,$row['recording_id']]);
        if($dup->fetchColumn())music_provider_v1_error('duplicate_audio',409,'An identical recording already exists in this workspace.');
        music_publish_assert_isrc($pdo,$workspace,$row);
        if($payload!=='')music_publish_map_song($pdo,$site,$song,$catalogId,$row,$payload);
        $public=music_provider_v1_public_recording($pdo,$current,$row['recording_id'],false);
        if($public['availability']!=='ready')music_provider_v1_error('recording_incomplete',503,'The recording is not ready to stream.');
        $pdo->prepare('INSERT INTO music_provider_publications_v1
            (workspace_id,site_id,source_key,source_revision,audio_sha256,catalog_track_id,recording_id,asset_id,grant_id,created_ms)
            VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$workspace,$site['site_id'],$key,$revision,$sha,$catalogId,$row['recording_id'],$row['current_asset_id'],$grant['grant_id'],$now]);
        if($batch)music_hosting_batch_confirm_v1($pdo,$site,$batch,
            ['recording_id'=>$row['recording_id'],'asset_id'=>$row['current_asset_id']],'uploaded');
    };
    music_catalog_write($pdo,$workspace,$grant['user'],'track','save',$fields,['audio_file'=>$upload],null,$commit,$resolve);
    $moved=[]; // Committed images remain owned by VP3 even if a receipt read fails.
    $saved=music_publish_receipts($pdo,$site,[$key])[$key]??throw new RuntimeException('Missing publication receipt');
    if($saved['source_revision']!==$revision||($payload!==''&&(music_publish_map($pdo,$site,'track',$key)['payload_hash']??'')!==$payload))
        music_publish_conflict();
    return $saved;
}

function music_provider_publish_action(PDO $pdo,string $bearer,array $body,array $files): array {
    $site=music_provider_v1_authenticate($pdo,$bearer,music_provider_v1_now());
    $mode=$body['action']??'';
    if(!in_array($mode,['connect.status','publish.status','publish.create','publish.sync','publish.inventory','publish.attach'],true))music_provider_v1_error('unsupported_action',403,'Unsupported action.');
    if(($mode!=='connect.status'||array_key_exists('site_id',$body))&&($body['site_id']??null)!==$site['site_id'])music_provider_v1_error('connection_inactive',403,'Check the site connection.');
    $installation=music_provider_v1_installation($pdo)['installation_id'];
    if(($body['installation_id']??null)!==$installation||($body['origin']??null)!==$site['origin'])
        music_provider_v1_error('connection_inactive',403,'The origin or installation changed.');
    music_provider_v1_management_fields($body,['installation_id','origin',...match($mode){
        'publish.inventory'=>['offset','snapshot'],'publish.attach'=>['grant_id','confirmed','source_key','sha256','recording_id','revision','isrc'],
        'publish.sync'=>['grant_id','confirmed','batch','song','expected_revision','recording_id'],
        'publish.create'=>['grant_id','confirmed','batch','song'],'publish.status'=>['keys','album_key','album_cover_sha256','hosting_snapshot','reviewed_batch'],default=>[]}]);
    if(isset($body['workspace_id'])||isset($body['csrf_token'])||(!in_array($mode,['publish.create','publish.sync'],true)&&$files))
        music_provider_v1_error('invalid_request',422,'Invalid site request.');
    $base=['ok'=>true,'installation_id'=>$installation,'site'=>music_provider_v1_site_projection($site)];
    music_provider_publish_require_schema($pdo);
    if($mode==='connect.status'){
        $context=music_edition_context_v1($pdo,$site);
        $base['edition_policy']=$context['policy'];
        $grant=$context['grant'];
    }else{
        $grant=music_provider_publish_grant($pdo,$site);
    }
    $base+=['catalog_sync'=>(int)music_provider_catalog_sync_ready($pdo),'enabled'=>$grant!==null,'grant_id'=>$grant['grant_id']??null];
    if($mode==='publish.inventory')return $base+music_publish_inventory($pdo,$site,$body,$grant);
    if($mode==='connect.status'){
        if (music_connect_v2_ready($pdo) && ($binding=music_connect_v2_binding($pdo,$site))) {
            $base+=['security'=>$binding['security'],'ttl_days'=>(int)$binding['ttl_days']];
        }
        $workspace=$pdo->prepare('SELECT workspace_name FROM artist_workspaces_v181 WHERE id=?');
        $workspace->execute([$site['workspace_id']]);
        return $base+['workspace_name'=>(string)$workspace->fetchColumn(),
            'stats'=>music_publish_summary($pdo,$site)]+music_publish_playback_status($pdo,$site,$installation);
    }
    if($mode==='publish.status'){
        if(!is_array($body['keys']??null))music_provider_v1_error('invalid_request',422,'Choose songs.');
        if(($body['hosting_snapshot']??false)===true)$base+=music_publish_playback_status($pdo,$site,$installation);
        $base['publications']=music_publish_receipts($pdo,$site,$body['keys']);
        if($grant&&!isset($body['album_key']))$base['inheritors']=music_publish_inheritors($pdo,$site,$base['publications']);
        $base['batch_support']=(int)schema_metadata_table_exists($pdo,'music_hosting_batches_v1');
        $limit=static fn($key)=>($bytes=ini_parse_quantity((string)ini_get($key)))>0?$bytes:PHP_INT_MAX;
        $base['upload_limits']=['file'=>min(67108864,$limit('upload_max_filesize')),'post'=>min(134217728,$limit('post_max_size')),
            'parts'=>(int)ini_get('max_file_uploads')];
        $base['batch_repair_support']=$base['batch_support'];
        if(isset($body['reviewed_batch'])){
            if(!$base['batch_support'])music_provider_v1_error('schema_unavailable',503,'Upgrade the VP3 playlist tables first.');
            $base['slots_confirmed']=music_hosting_batch_repair_v1($pdo,$site,$grant,$body['reviewed_batch']);
        }
        $base['activity_ready']=music_hosting_reconcile_v1($pdo,$site,$base['publications']);
        if(array_key_exists('album_key',$body)||array_key_exists('album_cover_sha256',$body)){
            if(count($body['keys'])!==1)music_provider_v1_error('invalid_request',422,'Check one song before reusing its album cover.');
            $key=music_publish_digest($body['album_key']??null);
            $sha=music_publish_digest($body['album_cover_sha256']??null);
            $base['album_cover_ready']=$grant&&$base['catalog_sync']&&music_publish_album_cover_ready($pdo,$site,$key,$sha);
        }
        return $base;
    }
    if(!$grant||$grant['grant_id']!==($body['grant_id']??null))
        music_provider_v1_error('publishing_disabled',403,'Grant publishing permission for this site in VP3.');
    if($mode==='publish.attach'){
        $published=music_publish_attach($pdo,$site,$body);
        $stage='linked';
    }else{
        if(($body['confirmed']??false)!==true||!is_array($body['song']??null)||array_diff(array_keys($files),['audio_file','cover_file','album_cover_file'])
            ||($mode==='publish.create')!==isset($files['audio_file']))
            music_provider_v1_error('invalid_request',422,'Confirm this recording before publishing.');
        if(isset($body['batch']))music_hosting_batch_check_v1($body['batch']);
        $published=music_publish_mapped_request($pdo,$site,$grant,$body,$files);
        $stage=$mode==='publish.create'?'uploaded':'synced';
    }
    if($published['status']==='published')music_provider_hosted_activity($pdo,$site,$published['recording_id'],$stage);
    return $base+['published'=>$published];
}
