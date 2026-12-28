<?php
declare(strict_types=1);

/** A stable, paged projection for this verified site. Include its tombstones
 * without disclosing any unrelated private recording or a storage path. */
function music_publish_inventory(PDO $db,array $site,array $body,?array $grant): array {
    $offset=music_provider_v1_management_integer($body['offset']??0,0,1000000);
    $wid=(int)$site['workspace_id'];$id=$site['site_id'];
    $selected=array_fill_keys(music_provider_v1_selection($db,$id),true);
    $q=$db->prepare("SELECT r.recording_id,r.current_asset_id,r.revision,t.title,a.sha256,t.album_id,t.track_number,t.cover_photo_id,
            al.title AS album_title,al.release_date,al.cover_photo_id AS album_cover,al.is_published AS album_published,al.visibility AS album_visibility
        FROM music_recordings_v1 r
        JOIN artist_catalog_tracks_v181 t ON t.workspace_id=r.workspace_id AND t.id=r.catalog_track_id
        JOIN tracks b ON b.id=t.source_track_id AND b.workspace_id=t.workspace_id
        LEFT JOIN artist_catalog_albums_v181 al ON al.workspace_id=t.workspace_id AND al.id=t.album_id
        LEFT JOIN music_assets_v1 a ON a.recording_id=r.recording_id AND a.workspace_id=r.workspace_id AND a.asset_id=r.current_asset_id
        WHERE r.workspace_id=? AND r.archived_at IS NULL AND t.visibility='public' AND t.is_published=1
            AND b.visibility='public' AND b.is_published=1 ORDER BY r.recording_id");
    $q->execute([$wid]);$public=$q->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    $q=$db->prepare('SELECT recording_id,source_key,source_revision,audio_sha256,asset_id FROM music_provider_publications_v1
        WHERE workspace_id=? AND site_id=? ORDER BY recording_id');
    $q->execute([$wid,$id]);$own=$q->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    $ids=array_keys($public+$own+$selected);sort($ids,SORT_STRING);
    $stamp=hash('sha256',music_provider_v1_json([$wid,$id,$site['revision'],$site['selection_revision'],$grant['grant_id']??null,$public,$own,$selected]));
    if(($offset||isset($body['snapshot']))&&($body['snapshot']??null)!==$stamp)
        music_provider_v1_error('inventory_changed',409,'Refresh the updated catalog.');
    $q=$db->prepare("SELECT recording_id,MAX(last_received_ms) FROM music_provider_sessions_v1
        WHERE site_id=? AND workspace_id=? AND started_ms IS NOT NULL AND listen_class='public_anonymous_unclassified'
        GROUP BY recording_id");
    $q->execute([$id,$wid]);$streams=$q->fetchAll(PDO::FETCH_KEY_PAIR);
    $items=[];
    $page=array_slice($ids,$offset,100);
    $receipts=music_publish_receipts($db,$site,array_column(array_intersect_key($own,array_flip($page)),'source_key'));
    foreach($page as $recording){
        $p=$own[$recording]??null;$r=$public[$recording]??null;
        $visible=null;
        if($r)try{$visible=music_provider_v1_public_recording($db,$site,$recording,false,$own);}
        catch(MusicProviderV1Exception $e){if($e->publicCode!=='unavailable')throw $e;}
        $changed=$p&&$visible&&($p['asset_id']!==$visible['asset_id']||$p['audio_sha256']!==$r['sha256']);
        $items[]=['id'=>$recording,'selected'=>isset($selected[$recording]),'title'=>$visible['metadata']['title']??'',
            'album'=>$visible['metadata']['album']??'','album_id'=>$visible['album_id']??null,
            'album_release_date'=>$visible['album_release_date']??'','track_number'=>$visible['track_number']??0,
            'artist'=>$visible['metadata']['performers'][0]['name']??'','duration_hint_seconds'=>$visible['duration_hint_seconds']??null,
            'artwork_source'=>$visible['artwork_source']??'none',
            'metadata_state'=>$receipts[$p['source_key']??'']['metadata_state']??null,
            'key'=>$p['source_key']??null,'revision'=>$p['source_revision']??null,'isrc'=>$visible['metadata']['isrc']??'',
            'sha'=>$visible&&($grant||$p)?$r['sha256']:null,'last'=>isset($streams[$recording])?(int)$streams[$recording]:null,
            'status'=>$changed?'changed':($visible['availability']??'unavailable')];
    }
    $next=$offset+count($items);
    return ['snapshot'=>$stamp,'total'=>count($ids),'next_offset'=>$next<count($ids)?$next:null,'items'=>$items,
        'max_bytes'=>min(67108864,...array_map(static fn($key)=>($bytes=ini_parse_quantity((string)ini_get($key)))>0
            ?($key==='post_max_size'?max(0,$bytes-65536):$bytes):67108864,['upload_max_filesize','post_max_size']))];
}

/** Attach one existing, public, byte-identical native VP3 upload. The caller
 * never selects another workspace, alters metadata or changes streaming rights. */
function music_publish_attach(PDO $db,array $site,array $body): array {
    if(($body['confirmed']??null)!==true)music_provider_v1_error('invalid_request',422,'Confirm the existing recording.');
    $key=music_publish_digest($body['source_key']??null);$sha=music_publish_digest($body['sha256']??null);
    $revision=music_publish_digest($body['revision']??null);$rid=music_provider_v1_uuid($body['recording_id']??null);
    return music_provider_v1_atomic($db,static function()use($db,$site,$body,$key,$sha,$revision,$rid){
        $wid=(int)$site['workspace_id'];$lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$db->prepare('SELECT id FROM artist_workspaces_v181 WHERE id=?'.$lock);
        $q->execute([$wid]);$q->fetchColumn();
        $current=music_provider_v1_authorize_site($db,$site['site_id'],music_provider_v1_now(),true);
        $grant=music_provider_publish_grant($db,$current,true);
        if(!$grant||$grant['grant_id']!==$body['grant_id']||$current['token_hash']!==$site['token_hash'])
            music_provider_v1_error('publishing_disabled',403,'Review the current publishing permission.');
        $public=music_provider_v1_public_recording($db,$current,$rid,false);
        $q=$db->prepare('SELECT sha256,stored_path FROM music_assets_v1 WHERE workspace_id=? AND recording_id=? AND asset_id=?'.$lock);
        $q->execute([$wid,$rid,$public['asset_id']]);$asset=$q->fetch(PDO::FETCH_ASSOC);
        $isrc=$body['isrc']??'';$other=$public['metadata']['isrc']??'';
        if($public['availability']!=='ready'||!$asset||$asset['sha256']!==$sha||($isrc!==''&&$other!==''&&$isrc!==$other)
            ||!($file=music_media_local_path($asset['stored_path']))||@hash_file('sha256',$file)!==$sha)
            music_provider_v1_error('publication_conflict',409,'The recordings do not match.');
        if($isrc!==''){
            $q=$db->prepare('SELECT metadata_json FROM music_recordings_v1 WHERE workspace_id=? AND recording_id<>? AND metadata_json LIKE ?');
            $q->execute([$wid,$rid,'%'.music_provider_v1_management_text($isrc,40).'%']);
            while($json=$q->fetchColumn())if((music_song_metadata_v1_decode($json)['isrc']??'')===$isrc)
                music_provider_v1_error('duplicate_isrc',409,'The ISRC needs review.');
        }
        $q=$db->prepare('SELECT * FROM music_provider_publications_v1 WHERE workspace_id=? AND (audio_sha256=? OR (site_id=? AND source_key=?))'.$lock);
        $q->execute([$wid,$sha,$current['site_id'],$key]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if($old){
            if($old['recording_id']!==$rid||$old['asset_id']!==$public['asset_id']||$old['audio_sha256']!==$sha||$old['site_id']!==$current['site_id']
                ||$old['source_key']!==$key||$old['source_revision']!==$revision)
                music_provider_v1_error('publication_conflict',409,'Review the existing publication.');
        }else{
            $db->prepare('INSERT INTO music_provider_publications_v1
                (workspace_id,site_id,source_key,source_revision,audio_sha256,catalog_track_id,recording_id,asset_id,grant_id,created_ms)
                VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$wid,$site['site_id'],$key,$revision,$sha,$public['catalog_track_id'],$rid,$public['asset_id'],$grant['grant_id'],music_provider_v1_now()]);
        }
        return music_publish_receipts($db,$current,[$key])[$key];
    });
}
