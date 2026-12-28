<?php
declare(strict_types=1);

/** Stable site keys, never caller-supplied VP3 workspace, album, or photo IDs. */
function music_publish_map(PDO $pdo,array $site,string $kind,string $key): ?array
{
    $q=$pdo->prepare('SELECT * FROM music_provider_catalog_map_v1 WHERE workspace_id=? AND site_id=? AND kind=? AND source_key=?');
    $q->execute([$site['workspace_id'],$site['site_id'],$kind,$key]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function music_publish_save_map(PDO $pdo,array $site,string $kind,string $key,int $id,bool $managed,
    string $revision,string $payload,string $cover): void
{
    if(!$pdo->inTransaction())throw new LogicException('Map the catalog inside the workspace transaction.');
    $scope=[$site['workspace_id'],$site['site_id'],$kind,$key];
    $pdo->prepare('DELETE FROM music_provider_catalog_map_v1 WHERE workspace_id=? AND site_id=? AND kind=? AND source_key=?')->execute($scope);
    $pdo->prepare('INSERT INTO music_provider_catalog_map_v1
        (workspace_id,site_id,kind,source_key,catalog_id,managed,native_revision,payload_hash,cover_sha256)
        VALUES(?,?,?,?,?,?,?,?,?)')->execute([...$scope,$id,(int)$managed,$revision,$payload,$cover]);
}

function music_publish_conflict(bool $album=false): never
{
    if($album)music_provider_v1_error('album_conflict',409,'Check the existing album and its artwork in VP3 before syncing.');
    music_provider_v1_error('publication_conflict',409,'The VP3 song changed. Review the existing recording before syncing.');
}

function music_publish_verify_grant(PDO $pdo,array $site,array $grant): array
{
    $current=music_provider_v1_authorize_site($pdo,$site['site_id'],music_provider_v1_now(),true);
    $permission=music_provider_publish_grant($pdo,$current,true);
    if(!$permission||$permission['grant_id']!==$grant['grant_id']||$site['token_hash']!==$current['token_hash'])
        music_provider_v1_error('publishing_disabled',403,'Publishing access changed. Review this site in VP3.');
    return $current;
}

function music_publish_assert_isrc(PDO $pdo,int $wid,array $row): void
{
    $isrc=music_song_metadata_v1_decode($row['metadata_json'])['isrc']??'';
    if($isrc==='')return;
    $similar=$pdo->prepare('SELECT metadata_json FROM music_recordings_v1 WHERE workspace_id=? AND recording_id<>? AND metadata_json LIKE ?');
    $similar->execute([$wid,$row['recording_id'],'%'.$isrc.'%']);
    while($raw=$similar->fetchColumn())if((music_song_metadata_v1_decode($raw)['isrc']??'')===$isrc)
        music_provider_v1_error('duplicate_isrc',409,'A recording with this ISRC already exists in VP3.');
}

function music_publish_art_error(): never
{
    music_provider_v1_error('invalid_artwork',422,'Review each cover. Use a JPG, PNG or WebP within the VP3 upload limit.');
}

/** Verify image bytes against the reviewed digest. Remote URLs and local paths are never accepted. */
function music_publish_art_check(mixed $digest,?array $upload): string
{
    if($digest===''&&$upload===null)return '';
    if(in_array($upload['error']??null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true))
        music_provider_v1_error('upload_too_large',413,'The artwork exceeds the VP3 upload limit.');
    $path=$upload['tmp_name']??null;
    if(!is_string($digest)||!preg_match('/^[a-f0-9]{64}$/D',$digest)||!is_string($path)||!is_uploaded_file($path)
        ||($upload['error']??-1)!==UPLOAD_ERR_OK||filesize($path)>8388608||!hash_equals($digest,(string)hash_file('sha256',$path)))
        music_publish_art_error();
    try{artist_media_v182_validate_photo_file($path);}catch(RuntimeException){music_publish_art_error();}
    return $digest;
}

function music_publish_album_fields(array $song,array $files): ?array
{
    $album=$song['album']??null;
    if($album===null){
        if(isset($files['album_cover_file']))music_publish_art_error();
        return null;
    }
    if(!is_array($album)||array_diff(array_keys($album),['source_key','title','release_date','description','genre','type','sort_order','cover_sha256']))
        music_provider_v1_error('invalid_metadata',422,'Check the album fields.');
    $text=static fn(string $key,int $max):string=>music_provider_v1_management_text($album[$key]??'',$max,true);
    $title=music_provider_v1_management_text($album['title']??null,190);
    if(trim(mb_substr(trim((string)($song['release']??'')),0,190))!==$title)music_provider_v1_error('invalid_metadata',422,'Check the album title on this song.');
    $date=$text('release_date',10);
    if($date!==''&&(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$parts)||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])))
        music_provider_v1_error('invalid_metadata',422,'Check the album release date.');
    return ['source_key'=>music_publish_digest($album['source_key']??null),'title'=>$title,'release_date'=>$date,
        'description'=>$text('description',2000),'genre'=>$text('genre',120),'type'=>$text('type',60),
        'sort_order'=>music_provider_v1_management_integer($album['sort_order']??0,0,999999999),
        // Missing album bytes may reference a previously mapped cover. The digest
        // must match the current public file again under the workspace lock.
        'cover_sha256'=>!isset($files['album_cover_file'])&&($album['cover_sha256']??'')!==''
            ?music_publish_digest($album['cover_sha256'])
            :music_publish_art_check($album['cover_sha256']??'',$files['album_cover_file']??null)];
}

/** Only reuse our mapped photo when it is still public and matches the expected bytes. */
function music_publish_photo(PDO $pdo,int $wid,string $title,string $sha,?array $file,array &$moved,?array $existing=null): int
{
    if($sha==='')return 0;
    if(!empty($existing['cover_photo_id'])){
        $art=music_provider_v1_artwork_for_catalog($pdo,$existing);
        if($art&&hash_file('sha256',$art['path'])===$sha)return (int)$existing['cover_photo_id'];
    }
    $path=artist_media_v182_store_photo($file??[],$wid);
    if($path==='')music_publish_art_error();
    $moved[]=$path;
    $name=mb_substr($title,0,184).' cover';
    $pdo->prepare("INSERT INTO artist_catalog_photos_v181 (workspace_id,title,image_path,caption,alt_text,visibility,is_published)
        VALUES(?,?,?,'',?,'public',1)")->execute([$wid,$name,$path,$name]);
    return (int)$pdo->lastInsertId();
}

/** The derived album title changes on other tracks when a mapped release is renamed. */
function music_publish_native_stamp(array $record,array $row=[]): string
{
    unset($record['updated_at'],$record['album']);
    if(!$row)foreach(['genre','release_type'] as $column)if(!isset($record[$column]))unset($record[$column]);
    $record=array_filter($record,'is_string',ARRAY_FILTER_USE_KEY);
    return hash('sha256',music_provider_v1_json([$record,$row['recording_id']??null,(int)($row['revision']??0)]));
}

/** Compare the current public projection to the last site-owned write independently
 * of audio identity. All three reads are bounded by a single receipt page. */
function music_publish_compare_native(PDO $pdo,array $site,array &$receipts): void
{
    $ids=[];$albums=[];
    foreach($receipts as $key=>&$receipt){
        if($receipt['status']!=='published')continue;
        if(!$receipt['can_sync']){$receipt['metadata_state']='attached';continue;}
        $ids[$receipt['catalog_track_id']]=$key;
        if($receipt['album_id'])$albums[$receipt['album_id']]=true;
    }unset($receipt);
    if(!$ids||!music_provider_catalog_sync_ready($pdo))return;
    $wid=(int)$site['workspace_id'];
    $marks=static fn($ids)=>implode(',',array_fill(0,count($ids),'?'));
    $q=$pdo->prepare("SELECT * FROM music_provider_catalog_map_v1 WHERE workspace_id=? AND site_id=?
        AND ((kind='track' AND catalog_id IN (".$marks($ids)."))".
        ($albums?" OR (kind='album' AND catalog_id IN (".$marks($albums)."))":'').")");
    $q->execute([$wid,$site['site_id'],...array_keys($ids),...array_keys($albums)]);
    $maps=[];
    while($r=$q->fetch(PDO::FETCH_ASSOC))$maps[$r['kind']][$r['catalog_id']]=$r;
    if($albums){
        $q=$pdo->prepare("SELECT * FROM artist_catalog_albums_v181 WHERE workspace_id=? AND id IN (".$marks($albums).")
            AND is_published=1 AND visibility='public'");
        $q->execute([$wid,...array_keys($albums)]);
        $albums=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'id');
    }
    $q=$pdo->prepare("SELECT t.*,r.recording_id AS _recording,r.revision AS _revision,
            r.metadata_json AS _metadata,w.revision AS _work_revision,w.metadata_json AS _work
        FROM artist_catalog_tracks_v181 t
        JOIN music_recordings_v1 r ON r.workspace_id=t.workspace_id AND r.catalog_track_id=t.id
        JOIN music_works_v1 w ON w.workspace_id=r.workspace_id AND w.work_id=r.work_id
        WHERE t.workspace_id=? AND t.id IN (".$marks($ids).") AND t.visibility='public' AND t.is_published=1
        AND r.archived_at IS NULL AND r.source_track_id=t.source_track_id");
    $q->execute([$wid,...array_keys($ids)]);
    while($track=$q->fetch(PDO::FETCH_ASSOC)){
        $id=$track['id'];$key=$ids[$id];$receipt=&$receipts[$key];
        $row=['recording_id'=>$track['_recording'],'revision'=>(int)$track['_revision']];
        $metadata=music_song_metadata_v1_decode($track['_metadata']);
        $staleWork=(int)($metadata['work_revision']??0)!==(int)$track['_work_revision'];
        $metadata=array_replace($metadata,music_song_metadata_v1_decode($track['_work']));
        unset($track['_recording'],$track['_revision'],$track['_work_revision'],$track['_metadata'],$track['_work']);
        $map=$maps['track'][$id]??null;
        $album=$albums[$receipt['album_id']]??null;
        $release=$maps['album'][$receipt['album_id']]??null;
        $changed=$staleWork||$row['recording_id']!==$receipt['recording_id']||
            ($map?($map['source_key']!==$key||music_publish_native_stamp($track,$row)!==$map['native_revision'])
                :($row['revision']!==1||!empty($track['album_id'])||!empty($track['cover_photo_id'])));
        $albumChanged=!empty($track['album_id'])&&(!$album||!$release||music_publish_native_stamp($album)!==$release['native_revision']);
        $receipt['metadata_state']=$changed?'native_changed':($albumChanged?'album_changed':(!$map?'legacy':
            ($release&&!$release['managed']?'shared_album':'mapped')));
        $receipt['can_sync']=!$changed&&!$albumChanged;
        if($release&&$release['managed']&&!isset($album['genre'],$album['release_type']))$receipt['album_pending']=true;
        // Only fields already public on a verified recording. No party IDs, file
        // locations, private columns, storage hashes or draft album metadata.
        $public=music_song_metadata_v1_public_projection($row+['work_id'=>''],$track,$metadata);
        $names=static fn($rows)=>implode(', ',array_column($rows,'name'));
        $writers=static fn($role)=>$names(array_filter($public['writers'],static fn($r)=>in_array($r['role'],[$role,'Words and music'],true)));
        $receipt['current']=[
            'title'=>$public['title'],'genre'=>$track['genre']??'','description'=>mb_substr((string)$track['description'],0,2000),
            'performing_artist'=>$names($public['performers']),'words_by'=>$writers('Lyrics'),'music_by'=>$writers('Music'),
            'publisher'=>$names($public['publishers']),'label'=>$public['label']['name'],'isrc'=>$public['isrc'],
            'iswc'=>$public['iswc'],'work_title'=>$public['work_title'],'recording_version'=>$public['recording_version'],
            'explicit'=>$public['explicit_content'],'language'=>$public['language'],
            'composition_copyright'=>$public['copyright_notice'],'master_copyright'=>$public['phonogram_notice'],
            'album_genre'=>$album['genre']??'','album_type'=>$album['release_type']??'',
            'album_date'=>$album['release_date']??'','album_description'=>mb_substr((string)($album['description']??''),0,2000),
            'album_source'=>$release['source_key']??'',
            'album_art'=>$release&&!empty($release['cover_sha256'])?hash('sha256',$release['cover_sha256']):'',
            'song_art'=>$map&&!empty($map['cover_sha256'])?hash('sha256',$map['cover_sha256']):''];
        unset($ids[$id],$receipt);
    }
    foreach($ids as $key){
        $receipts[$key]['metadata_state']='native_changed';
        $receipts[$key]['can_sync']=false;
    }
}

/** A grant can preview public inheritors that are absent from Stoneward's local list.
 * Album IDs come only from verified receipts, never from a caller-supplied ID. */
function music_publish_inheritors(PDO $pdo,array $site,array $receipts):array
{
    $albums=[];
    foreach($receipts as $r)if(!empty($r['album_id'])&&!empty($r['current']['album_source'])&&
        ($r['metadata_state']??'')==='mapped')$albums[$r['album_id']]=$r['current']['album_source'];
    if(!$albums)return [];
    $q=$pdo->prepare("SELECT t.album_id,t.id,t.title FROM artist_catalog_tracks_v181 t
        JOIN tracks b ON b.id=t.source_track_id AND b.workspace_id=t.workspace_id
        JOIN music_recordings_v1 r ON r.workspace_id=t.workspace_id AND r.catalog_track_id=t.id
            AND r.source_track_id=b.id AND r.archived_at IS NULL
        WHERE t.workspace_id=? AND t.visibility='public' AND t.is_published=1 AND b.visibility='public'
            AND b.is_published=1 AND COALESCE(t.cover_photo_id,0)=0 AND t.album_id IN (".
        implode(',',array_fill(0,count($albums),'?')).") ORDER BY t.track_number,t.id");
    $q->execute([$site['workspace_id'],...array_keys($albums)]);
    $result=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC))$result[$albums[$row['album_id']]][$row['id']]=$row['title'];
    return $result;
}

function music_publish_cover_matches(PDO $pdo,?array $map,?array $album,string $sha): bool
{
    if(!$map||!$album||$sha===''||$map['cover_sha256']!==$sha||$map['native_revision']!==music_publish_native_stamp($album))return false;
    $art=music_provider_v1_artwork_for_catalog($pdo,$album);
    return $art&&@hash_file('sha256',$art['path'])===$sha;
}

/** A one-release hint for this site's next upload. It grants no access to artwork bytes. */
function music_publish_album_cover_ready(PDO $pdo,array $site,string $key,string $sha): bool
{
    $map=music_publish_map($pdo,$site,'album',$key);
    return $map&&music_publish_cover_matches($pdo,$map,
        music_provider_v1_public_album($pdo,(int)$site['workspace_id'],(int)$map['catalog_id']),$sha);
}

function music_publish_album(PDO $pdo,array $site,array $grant,?array $album,?array $file,array &$moved,bool $sync=false): int
{
    if(!$album)return 0;
    $wid=(int)$site['workspace_id'];
    if(!music_workspace_resources_v330_can_manage($pdo,$wid,'albums',$grant['user']))
        music_provider_v1_error('publishing_disabled',403,'Album management is unavailable in this workspace.');
    $key=$album['source_key'];$sha=$album['cover_sha256'];
    $values=array_intersect_key($album,array_flip(['title','description','release_date','sort_order']));
    $originalValues=$values;
    $values+=['genre'=>$album['genre'],'release_type'=>$album['type']];
    $payload=hash('sha256',music_provider_v1_json([$values,$sha]));
    $map=music_publish_map($pdo,$site,'album',$key);
    $id=(int)($map['catalog_id']??0);
    $existing=$id?music_provider_v1_public_album($pdo,$wid,$id):null;
    if($sha!==''&&$file===null&&!music_publish_cover_matches($pdo,$map,$existing,$sha))music_publish_art_error();
    if($map){
        if(!$existing||music_publish_native_stamp($existing)!==$map['native_revision'])music_publish_conflict(true);
        // An empty reference is not an instruction to remove a known good shared cover.
        if($sha===''&&$map['cover_sha256']!=='')music_publish_art_error();
        $oldProjection=!isset($existing['genre'],$existing['release_type'])
            &&hash('sha256',music_provider_v1_json([$originalValues,$sha]))===$map['payload_hash'];
        if($payload===$map['payload_hash']||($oldProjection&&(!$sync||!$map['managed']))){
            if($sha===''||$file===null||music_publish_cover_matches($pdo,$map,$existing,$sha))return $id;
            music_publish_conflict(true);
        }
        // An older queued song must never revert a reviewed release. A new song
        // may only add a missing cover to an otherwise unchanged managed album.
        if(!$map['managed']||(!$sync&&($sha===''||$map['cover_sha256']!==''
            ||hash('sha256',music_provider_v1_json([$values,'']))!==$map['payload_hash'])))music_publish_conflict(true);
    }
    // A uniquely matching public native release can be referenced but never overwritten.
    // Draft/private albums stay invisible. Ambiguous names require review in VP3.
    // Two independent, stable source keys from the same site can share a title.
    // Never reassign one managed album to another source or match by name alone.
    $q=$pdo->prepare("SELECT a.id FROM artist_catalog_albums_v181 a
        WHERE a.workspace_id=? AND a.is_published=1 AND a.visibility='public' AND LOWER(a.title)=LOWER(?) AND a.id<>?
        AND NOT EXISTS (SELECT 1 FROM music_provider_catalog_map_v1 m WHERE m.workspace_id=a.workspace_id
            AND m.site_id=? AND m.kind='album' AND m.managed=1 AND m.catalog_id=a.id) LIMIT 2");
    $q->execute([$wid,$album['title'],$id,$site['site_id']]);$matches=$q->fetchAll(PDO::FETCH_COLUMN);
    if($matches){
        if($map||count($matches)!==1||($album['release_date']===''&&$sha===''))music_publish_conflict(true);
        $id=(int)$matches[0];
        $existing=music_provider_v1_public_album($pdo,$wid,$id);
        $q=$pdo->prepare("SELECT 1 FROM music_provider_catalog_map_v1 WHERE workspace_id=? AND kind='album' AND catalog_id=?");
        $q->execute([$wid,$id]);
        if(!$existing||$q->fetchColumn()||($album['release_date']!==''&&$existing['release_date']!==$album['release_date']))music_publish_conflict(true);
        $art=music_provider_v1_artwork_for_catalog($pdo,$existing);
        if($sha!==''&&(!$art||hash_file('sha256',$art['path'])!==$sha))music_publish_conflict(true);
        // A legacy public release may lack a Player row. The canonical track
        // writer will need that row too. Capture the resulting mapping once.
        if(empty($existing['source_album_id'])){
            music_workspace_resources_v330_ensure_source_album($pdo,$wid,$id);
            $existing=music_provider_v1_public_album($pdo,$wid,$id);
            if(!$existing||empty($existing['source_album_id']))music_publish_conflict(true);
        }
        music_publish_save_map($pdo,$site,'album',$key,$id,false,music_publish_native_stamp($existing),$payload,$sha);
        return $id;
    }
    $photo=music_publish_photo($pdo,$wid,$album['title'],$sha,$file,$moved,$existing);
    $id=music_catalog_write($pdo,$wid,$grant['user'],'album','save',$values+[
        'id'=>$id,'cover_photo_id'=>$photo,'is_published'=>1,'visibility'=>'public']);
    // Canonical Album save synchronizes Player fields. These two additional
    // native artist attributes have no equivalent on the legacy Player row.
    $pdo->prepare('UPDATE artist_catalog_albums_v181 SET genre=?,release_type=? WHERE workspace_id=? AND id=?')
        ->execute([$album['genre'],$album['type'],$wid,$id]);
    $current=music_provider_v1_public_album($pdo,$wid,$id);
    if(!$current||empty($current['source_album_id']))music_publish_conflict(true);
    music_publish_save_map($pdo,$site,'album',$key,$id,true,music_publish_native_stamp($current),$payload,$sha);
    return $id;
}

function music_publish_map_song(PDO $pdo,array $site,array $song,int $id,array $row,string $payload): void
{
    $catalog=music_song_metadata_v1_catalog($pdo,(int)$site['workspace_id'],$id);
    if(!$catalog)music_publish_conflict();
    music_publish_save_map($pdo,$site,'track',$song['source_key'],$id,true,music_publish_native_stamp($catalog,$row),
        $payload,$song['cover_sha256']??'');
}

/** Keep canonical credit identities when only artwork or album details change. */
function music_publish_sync_credits(PDO $pdo,int $wid,array $row,array $incoming): array
{
    $prior=music_song_metadata_v1_decode($row['metadata_json']);
    $work=music_song_metadata_v1_work_row($pdo,$wid,$row['work_id'],true);
    if(!$work||(int)$work['revision']!==(int)$prior['work_revision'])music_publish_conflict();
    foreach(['writers','publishers','performers'] as $group){
        foreach($incoming[$group] as $n=>$credit){
            foreach($prior[$group] as $saved)if($saved['name']===$credit['name']&&$saved['role']===$credit['role']){
                $incoming[$group][$n]=$saved;
                break;
            }
        }
    }
    if($incoming['label']['name']===$prior['label']['name'])$incoming['label']=$prior['label'];
    return $incoming+['work_revision'=>(int)$work['revision']];
}

/** A sync can update only a public song this site originally uploaded. Neither
 * native attach-only links nor local browser IDs confer editing rights. */
function music_publish_sync(PDO $pdo,array $site,array $grant,array $body,array $files,array $fields,?array $album,
    string $payload,array &$moved): array
{
    $song=$body['song'];$key=$song['source_key'];$wid=(int)$site['workspace_id'];
    $expected=music_publish_digest($body['expected_revision']??null);
    $rid=music_provider_v1_uuid($body['recording_id']??null);
    return music_catalog_transaction($pdo,$wid,static function()use($pdo,$wid,$site,$grant,$song,$files,$fields,$album,
        $key,$expected,$rid,$payload,&$moved,$body):array{
        $current=music_publish_verify_grant($pdo,$site,$grant);
        $receipt=music_publish_receipts($pdo,$site,[$key])[$key]??null;
        if(!$receipt||!$receipt['can_sync']||$receipt['recording_id']!==$rid||$receipt['status']!=='published')music_publish_conflict();
        $q=$pdo->prepare('SELECT audio_sha256 FROM music_provider_publications_v1 WHERE site_id=? AND source_key=?');
        $q->execute([$site['site_id'],$key]);
        if($q->fetchColumn()!==$song['sha256'])music_publish_conflict();
        if(isset($body['batch']))music_hosting_batch_confirm_v1($pdo,$site,music_hosting_batch_check_v1($body['batch']),$receipt,'synced');
        $id=$receipt['catalog_track_id'];
        $catalog=artist_music_v185_track($pdo,$wid,$id);
        $row=music_song_metadata_v1_row($pdo,$wid,$id,true);
        $map=music_publish_map($pdo,$site,'track',$key);
        if(!$row||!$catalog||$row['recording_id']!==$rid||$row['current_asset_id']!==$receipt['asset_id'])music_publish_conflict();
        if($map){
            if((int)$map['catalog_id']!==$id||music_publish_native_stamp($catalog,$row)!==$map['native_revision'])music_publish_conflict();
            if($receipt['source_revision']===$song['revision']){
                if($payload!==$map['payload_hash'])music_publish_conflict();
                if(empty($receipt['album_pending']))return $receipt;
            }
        }elseif((int)$row['revision']!==1||!empty($catalog['album_id'])||!empty($catalog['cover_photo_id'])){
            // Older Stoneward uploads had neither album links nor custom artwork.
            music_publish_conflict();
        }
        if(!hash_equals($receipt['source_revision'],$expected))music_publish_conflict();
        $public=music_provider_v1_public_recording($pdo,$current,$rid,false);
        if($public['availability']!=='ready')music_publish_conflict();
        if(!empty($catalog['cover_photo_id'])&&empty($song['cover_sha256'])
            &&(($song['artwork_action']??null)!=='inherit'||empty($album['cover_sha256'])))music_publish_art_error();
        $fields['album_id']=music_publish_album($pdo,$current,$grant,$album,$files['album_cover_file']??null,$moved,true);
        $fields['cover_photo_id']=music_publish_photo($pdo,$wid,$fields['title'],$song['cover_sha256']??'',$files['cover_file']??null,$moved,$catalog);
        // Album renames update the denormalized label inside this same transaction.
        $fields['revision']=music_catalog_revision(artist_music_v185_track($pdo,$wid,$id));
        $fields['metadata_revision']=(int)$row['revision'];
        $fields['music_metadata']=music_publish_sync_credits($pdo,$wid,$row,$fields['music_metadata']);
        $fields['id']=$id;
        unset($fields['request_key']);
        music_catalog_write($pdo,$wid,$grant['user'],'track','save',$fields);
        $saved=music_song_metadata_v1_row($pdo,$wid,$id,true);
        if(!$saved||$saved['recording_id']!==$rid||$saved['current_asset_id']!==$receipt['asset_id'])music_publish_conflict();
        music_publish_assert_isrc($pdo,$wid,$saved);
        music_publish_verify_grant($pdo,$site,$grant);
        music_publish_map_song($pdo,$site,$song,$id,$saved,$payload);
        $pdo->prepare('UPDATE music_provider_publications_v1 SET source_revision=? WHERE workspace_id=? AND site_id=? AND source_key=?')
            ->execute([$song['revision'],$wid,$site['site_id'],$key]);
        return music_publish_receipts($pdo,$site,[$key])[$key];
    });
}

/** Verify both content-addressed covers before starting native catalog work.
 * Any failure rolls back the whole release, track, and photo records together. */
function music_publish_mapped_request(PDO $pdo,array $site,array $grant,array $body,array $files): array
{
    if($pdo->inTransaction())music_provider_v1_error('transaction_boundary_required',409,'Publish each song in its own transaction.');
    $song=$body['song'];$sync=$body['action']==='publish.sync';
    if(array_diff(array_keys($song),['source_key','revision','sha256','size','extension','title','artist','release','genre',
        'metadata','isrc','duration_ms','album','track_number','description','cover_sha256','artwork_action']))
        music_provider_v1_error('invalid_request',422,'Unsupported song field.');
    $key=music_publish_digest($song['source_key']??null);
    music_publish_digest($song['revision']??null);
    music_publish_digest($song['sha256']??null);
    $mapped=$sync||array_intersect(['album','cover_sha256','description','track_number'],array_keys($song));
    if($mapped&&!music_provider_catalog_sync_ready($pdo))
        music_provider_v1_error('schema_unavailable',503,'Run Database Upgrade on VP3 before syncing albums or artwork.');
    $fields=music_publish_song_fields($song,hash('sha256','stoneward-publish|'.$site['site_id'].'|'.$key));
    $album=music_publish_album_fields($song,$files);
    $cover=music_publish_art_check($song['cover_sha256']??'',$files['cover_file']??null);
    if(isset($song['artwork_action'])&&(!$sync||$song['artwork_action']!=='inherit'||$cover!==''||empty($album['cover_sha256'])))
        music_publish_art_error();
    $payload=hash('sha256',music_provider_v1_json([$album,$fields,$cover]));
    $moved=[];
    try{
        if($sync)return music_publish_sync($pdo,$site,$grant,$body,$files,$fields,$album,$payload,$moved);
        $resolve=$mapped?static function()use($pdo,$site,$grant,$album,$files,$cover,$fields,&$moved):array{
            $current=music_publish_verify_grant($pdo,$site,$grant);
            return ['album_id'=>music_publish_album($pdo,$current,$grant,$album,$files['album_cover_file']??null,$moved),
                'cover_photo_id'=>music_publish_photo($pdo,(int)$site['workspace_id'],$fields['title'],$cover,$files['cover_file']??null,$moved)];
        }:null;
        return music_publish_upload($pdo,$site,$grant,$song,$files['audio_file'],$fields,$resolve,$mapped?$payload:'',$moved,isset($body['batch'])?music_hosting_batch_check_v1($body['batch']):null);
    }catch(Throwable $e){
        foreach($moved as $path)artist_media_v182_delete_owned_photo((int)$site['workspace_id'],$path);
        if($e instanceof MusicProviderV1Exception)throw $e;
        if((int)$e->getCode()===409)music_publish_conflict();
        if((int)$e->getCode()===422)music_provider_v1_error('invalid_metadata',422,'Review the song fields or upload limits.');
        throw $e;
    }
}
