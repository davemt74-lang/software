<?php
declare(strict_types=1);
require_once __DIR__.'/music-provider-publishing-grant-v1.php';
require_once __DIR__.'/music-catalog.php';
require_once __DIR__.'/music-provider-inventory-v1.php';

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
    $q=$pdo->prepare("SELECT p.*,r.current_asset_id,r.archived_at,t.is_published,t.visibility,a.sha256 AS current_sha256
        FROM music_provider_publications_v1 p
        LEFT JOIN music_recordings_v1 r ON r.workspace_id=p.workspace_id AND r.recording_id=p.recording_id
        LEFT JOIN music_assets_v1 a ON a.workspace_id=p.workspace_id AND a.recording_id=p.recording_id AND a.asset_id=r.current_asset_id
        LEFT JOIN artist_catalog_tracks_v181 t ON t.workspace_id=p.workspace_id AND t.id=p.catalog_track_id
        WHERE p.workspace_id=? AND p.site_id=? AND p.source_key IN ($in)");
    $q->execute([$site['workspace_id'],$site['site_id'],...$keys]);
    $result=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $status=empty($row['is_published'])||$row['visibility']!=='public'||$row['archived_at']!==null||!$row['current_asset_id']
            ?'unavailable':($row['current_asset_id']===$row['asset_id']&&$row['current_sha256']===$row['audio_sha256']?'published':'changed');
        $result[$row['source_key']]=['catalog_track_id'=>(int)$row['catalog_track_id'],'recording_id'=>$row['recording_id'],
            'asset_id'=>$row['asset_id'],'source_revision'=>$row['source_revision'],'status'=>$status,
            'published_at'=>gmdate('c',intdiv((int)$row['created_ms'],1000))];
    }
    return $result;
}

/** A single site-scoped readiness check. Playback still verifies each media ticket. */
function music_publish_streamable_ids(PDO $pdo,array $site): array {
    $q=$pdo->prepare("SELECT r.recording_id,a.asset_id,a.sha256,a.byte_size,a.stored_path,t.audio_path,
        p.asset_id AS origin_asset,p.audio_sha256 FROM music_provider_selections_v1 s
        JOIN music_recordings_v1 r ON r.recording_id=s.recording_id AND r.workspace_id=? AND r.archived_at IS NULL
        JOIN artist_catalog_tracks_v181 t ON t.id=r.catalog_track_id AND t.workspace_id=r.workspace_id
        JOIN tracks b ON b.id=t.source_track_id AND b.workspace_id=r.workspace_id
        JOIN music_assets_v1 a ON a.recording_id=r.recording_id AND a.workspace_id=r.workspace_id AND a.asset_id=r.current_asset_id
        LEFT JOIN music_provider_publications_v1 p ON p.workspace_id=r.workspace_id AND p.site_id=s.site_id AND p.recording_id=r.recording_id
        WHERE s.site_id=? AND t.visibility='public' AND t.is_published=1 AND b.visibility='public' AND b.is_published=1");
    $q->execute([$site['workspace_id'],$site['site_id']]);$ready=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $origin=$row['origin_asset']===null?null:['asset_id'=>$row['origin_asset'],'audio_sha256'=>$row['audio_sha256']];
        if(music_provider_v1_asset_ready($row,(string)$row['audio_path'],$origin))$ready[]=$row['recording_id'];
    }
    return $ready;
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
        'release_date','composition_copyright','master_copyright','label']))music_provider_v1_error('invalid_metadata',422,'Review the song credits.');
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
    $ms=music_provider_v1_management_integer($song['duration_ms']??null,1,604800000);
    // An album name supplies context only. It cannot publish or modify a workspace album.
    return ['title'=>$title,'genre'=>$read('genre',120),'duration_seconds'=>max(1,(int)round($ms/1000)),
        'credits'=>implode(' · ',array_filter([$read('release',240),$field('release_date',40)])),
        'visibility'=>'public','is_published'=>1,'request_key'=>$request,'metadata_revision'=>0,'music_metadata'=>$metadata];
}

function music_publish_upload(PDO $pdo,array $site,array $grant,array $song,array $upload): array {
    $workspace=(int)$site['workspace_id'];$key=music_publish_digest($song['source_key']??null);
    $revision=music_publish_digest($song['revision']??null);$sha=music_publish_digest($song['sha256']??null);
    if(array_diff(array_keys($song),['source_key','revision','sha256','size','extension','title','artist','release','genre','metadata','isrc','duration_ms']))
        music_provider_v1_error('invalid_request',422,'Unsupported song field.');
    $ext=$song['extension']??null;
    if(!in_array($ext,['mp3','wav'],true))music_provider_v1_error('invalid_audio',422,'Choose a full MP3 or WAV.');
    if(in_array($upload['error']??null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true))
        music_provider_v1_error('upload_too_large',413,'The file exceeds the VP3 upload limit.');
    $path=$upload['tmp_name']??null;
    if(!is_string($path)||!is_uploaded_file($path)||($upload['error']??-1)!==UPLOAD_ERR_OK||
        filesize($path)!==music_provider_v1_management_integer($song['size']??null,44,67108864)||
        !hash_equals($sha,(string)hash_file('sha256',$path)))music_provider_v1_error('invalid_audio',422,'Check the uploaded recording.');
    $upload['name']='listening.'.$ext;
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
    if(!in_array($mime,$ext==='mp3'?['audio/mpeg']:['audio/wav','audio/x-wav','audio/vnd.wave'],true))
        music_provider_v1_error('invalid_audio',422,'The file does not match the stated audio format.');
    $request=hash('sha256','stoneward-publish|'.$site['site_id'].'|'.$key);
    $fields=music_publish_song_fields($song,$request);
    $existing=music_publish_receipts($pdo,$site,[$key])[$key]??null;
    if($existing){
        $prior=$pdo->prepare('SELECT audio_sha256 FROM music_provider_publications_v1 WHERE site_id=? AND source_key=?');
        $prior->execute([$site['site_id'],$key]);
        if($existing['source_revision']!==$revision||$existing['status']!=='published'||$prior->fetchColumn()!==$sha)
            music_provider_v1_error('publication_conflict',409,'Review the existing song in VP3 before making changes.');
        return $existing;
    }
    $commit=static function(int $catalogId)use($pdo,$workspace,$site,$grant,$key,$sha,$revision): void {
        $now=music_provider_v1_now();
        $current=music_provider_v1_authorize_site($pdo,$site['site_id'],$now,true);
        $permission=music_provider_publish_grant($pdo,$current,true);
        if(!$permission||$permission['grant_id']!==$grant['grant_id']||$site['token_hash']!==$current['token_hash'])
            music_provider_v1_error('publishing_disabled',403,'Publishing access changed. Review this site in VP3.');
        $row=music_song_metadata_v1_row($pdo,$workspace,$catalogId,true);
        if(!$row||!$row['current_asset_id']||empty($row['source_track_id']))
            music_provider_v1_error('recording_incomplete',503,'Could not link the recording to the workspace.');
        $dup=$pdo->prepare('SELECT recording_id FROM music_assets_v1 WHERE workspace_id=? AND sha256=? AND recording_id<>? LIMIT 1');
        $dup->execute([$workspace,$sha,$row['recording_id']]);
        if($dup->fetchColumn())music_provider_v1_error('duplicate_audio',409,'An identical recording already exists in this workspace.');
        $isrc=music_song_metadata_v1_decode($row['metadata_json'])['isrc']??'';
        if($isrc!==''){
            $similar=$pdo->prepare('SELECT metadata_json FROM music_recordings_v1 WHERE workspace_id=? AND recording_id<>? AND metadata_json LIKE ?');
            $similar->execute([$workspace,$row['recording_id'],'%'.$isrc.'%']);
            while($raw=$similar->fetchColumn())if((music_song_metadata_v1_decode($raw)['isrc']??'')===$isrc)
                music_provider_v1_error('duplicate_isrc',409,'A recording with this ISRC already exists in VP3.');
        }
        $public=music_provider_v1_public_recording($pdo,$current,$row['recording_id'],false);
        if($public['availability']!=='ready')music_provider_v1_error('recording_incomplete',503,'The recording is not ready to stream.');
        $pdo->prepare('INSERT INTO music_provider_publications_v1
            (workspace_id,site_id,source_key,source_revision,audio_sha256,catalog_track_id,recording_id,asset_id,grant_id,created_ms)
            VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$workspace,$site['site_id'],$key,$revision,$sha,$catalogId,$row['recording_id'],$row['current_asset_id'],$grant['grant_id'],$now]);
    };
    try{
        music_catalog_write($pdo,$workspace,$grant['user'],'track','save',$fields,['audio_file'=>$upload],null,$commit);
    }catch(MusicProviderV1Exception $error){throw $error;}
    catch(RuntimeException $error){
        if((int)$error->getCode()===409)music_provider_v1_error('publication_conflict',409,'Review the existing VP3 song.');
        if((int)$error->getCode()===422)music_provider_v1_error('invalid_metadata',422,'Review the song fields or upload limits.');
        throw $error;
    }
    return music_publish_receipts($pdo,$site,[$key])[$key]??throw new RuntimeException('Missing publication receipt');
}

function music_provider_publish_action(PDO $pdo,string $bearer,array $body,array $files): array {
    $site=music_provider_v1_authenticate($pdo,$bearer,music_provider_v1_now());
    $mode=$body['action']??'';
    if(!in_array($mode,['connect.status','publish.status','publish.create','publish.inventory','publish.attach'],true))music_provider_v1_error('unsupported_action',403,'Unsupported action.');
    if($mode!=='connect.status'&&($body['site_id']??null)!==$site['site_id'])music_provider_v1_error('connection_inactive',403,'Check the site connection.');
    $installation=music_provider_v1_installation($pdo)['installation_id'];
    if(($body['installation_id']??null)!==$installation||($body['origin']??null)!==$site['origin'])
        music_provider_v1_error('connection_inactive',403,'The origin or installation changed.');
    music_provider_v1_management_fields($body,['installation_id','origin',...match($mode){
        'publish.inventory'=>['offset','snapshot'],'publish.attach'=>['grant_id','confirmed','source_key','sha256','recording_id','revision','isrc'],
        'publish.create'=>['grant_id','confirmed','song'],'publish.status'=>['keys'],default=>[]}]);
    if(isset($body['workspace_id'])||isset($body['csrf_token'])||($mode!=='publish.create'&&$files))
        music_provider_v1_error('invalid_request',422,'Invalid site request.');
    $base=['ok'=>true,'installation_id'=>$installation,'site'=>music_provider_v1_site_projection($site)];
    music_provider_publish_require_schema($pdo);
    $grant=music_provider_publish_grant($pdo,$site);
    $base+=['enabled'=>$grant!==null,'grant_id'=>$grant['grant_id']??null];
    if($mode==='publish.inventory')return $base+music_publish_inventory($pdo,$site,$body,$grant);
    if($mode==='connect.status'){
        if (music_connect_v2_ready($pdo) && ($binding=music_connect_v2_binding($pdo,$site))) {
            $base+=['security'=>$binding['security'],'ttl_days'=>(int)$binding['ttl_days']];
        }
        $workspace=$pdo->prepare('SELECT workspace_name FROM artist_workspaces_v181 WHERE id=?');
        $workspace->execute([$site['workspace_id']]);
        return $base+['workspace_name'=>(string)$workspace->fetchColumn(),
            'recording_ids'=>music_provider_v1_selection($pdo,$site['site_id']),
            'streamable_ids'=>music_publish_streamable_ids($pdo,$site),'stats'=>music_publish_summary($pdo,$site)];
    }
    if($mode==='publish.status'){
        if(!is_array($body['keys']??null))music_provider_v1_error('invalid_request',422,'Choose songs.');
        return $base+['publications'=>music_publish_receipts($pdo,$site,$body['keys'])];
    }
    if(!$grant||$grant['grant_id']!==($body['grant_id']??null))
        music_provider_v1_error('publishing_disabled',403,'Grant publishing permission for this site in VP3.');
    if($mode==='publish.attach')return $base+['published'=>music_publish_attach($pdo,$site,$body)];
    if(($body['confirmed']??false)!==true||!is_array($body['song']??null)||array_keys($files)!==['audio_file'])
        music_provider_v1_error('invalid_request',422,'Confirm this recording before publishing.');
    $published=music_publish_upload($pdo,$site,$grant,$body['song'],$files['audio_file']);
    if($published['status']==='published')music_provider_hosted_activity($pdo,$site,$published['recording_id'],'uploaded');
    return $base+['published'=>$published];
}
