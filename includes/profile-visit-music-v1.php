<?php
declare(strict_types=1);

/** This is a detail of a confirmed visit. Never modify the immutable event,
 * add a notification or report a billable/analytics play. */
function vp3_profile_visit_music_ready_v1(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT arrival_item_id,source_event_id,owner_user_id,recording_id,reported_at_ms
            FROM profile_visit_music_v1 WHERE 1=0');
        return true;
    } catch (PDOException $e) {
        if(in_array((string)$e->getCode(),['42S02','42S22'],true)||($e->errorInfo[1]??0)===1)return false;
        throw $e;
    }
}

function vp3_profile_visit_music_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Visit music requires a separate database upgrade.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $id=$mysql?'BIGINT UNSIGNED':'INTEGER';
    $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS profile_visit_music_v1 (
        arrival_item_id $id NOT NULL, source_event_id BIGINT NOT NULL, owner_user_id BIGINT NOT NULL,
        recording_id CHAR(36) NOT NULL, reported_at_ms BIGINT NOT NULL,
        PRIMARY KEY (arrival_item_id,recording_id),
        FOREIGN KEY (arrival_item_id) REFERENCES profile_speech_items_pa4a(id) ON DELETE CASCADE
    )".$suffix);
}

/** Retain only playable canonical IDs on the bounded, session-local receipt. */
function vp3_profile_visit_music_page_v1(int $workspaceId,array $tracks): array
{
    $recordings=[];
    foreach($tracks as $track){
        if(!empty($track['available'])&&!empty($track['audio_url'])){
            $recordings[(int)$track['catalog_track_id']]=$track['recording_id'];
        }
    }
    return ['workspace_id'=>$workspaceId,'recordings'=>$recordings,'issued_ms'=>vp3_profile_speech_now_pa4a()];
}

/** Progress is browser-reported. The browser cannot choose a visitor, event,
 * recording from another page or title. No read creates or renews a visit. */
function vp3_profile_visit_music_report_v1(PDO $pdo,array $profile,?array $viewer,array $post): bool
{
    $ticket=$post['vp3_music_visit']??null;
    $track=$post['catalog_track_id']??null;
    if(count($post)!==2||!is_string($ticket)||!is_string($track)||!preg_match('/\A[1-9][0-9]{0,15}\z/D',$track))return false;
    $page=vp3_profile_visit_receipt_v1($ticket,$profile,$viewer);
    $music=$page['music']??[];
    $eventId=(int)($page['event_id']??0);
    $recording=$music['recordings'][(int)$track]??null;
    $now=vp3_profile_speech_now_pa4a();
    if($eventId<1||!is_string($recording)||$now-(int)$music['issued_ms']<3000)return false;

    require_once __DIR__.'/music-discovery-profile-v1.php';
    $owner=(int)$profile['user_id'];
    $artist=vp3_music_discovery_artist_v1($pdo,(int)$music['workspace_id'],$viewer);
    if(!$artist||$artist['artist_user_id']!==$owner)return false;
    $current=vp3_music_discovery_recording_v1($pdo,$artist,(int)$track,$viewer);
    if(empty($current['available'])||$current['recording_id']!==$recording)return false;

    vp3_profile_speech_dependencies_pa4a();
    $ctx=vp3_profile_agent_public_context_v110($pdo,$profile,$viewer,true);
    return vp3_profile_handoff_atomic_pa3($pdo,static function()use($pdo,$ctx,$owner,$eventId,$recording,$now){
        $snapshot=vp3_profile_speech_snapshot_pa4a($ctx);
        $principal=hash('sha256','profile-speech|'.$owner.'|'.$snapshot['visitor_user_id'].'|'.$snapshot['credential_hash']);
        // Lock the existing assignment like page arrival, without creating one.
        $q=$pdo->prepare('SELECT id,arrival_generation FROM profile_visitor_voices_pa4a
            WHERE owner_user_id=? AND principal_hash=?'.vp3_profile_handoff_lock_pa3($pdo));
        $q->execute([$owner,$principal]);
        $voice=$q->fetch(PDO::FETCH_ASSOC);
        if(!$voice)return false;
        $item=vp3_profile_speech_visit_item_pa4a($pdo,$ctx,$voice,$eventId);
        if(!$item||(int)$voice['arrival_generation']!==(int)$item['arrival_generation']
            ||$now<(int)$item['created_at_ms']||$now-(int)$item['created_at_ms']>=VP3_PROFILE_SPEECH_ARRIVAL_MS_PA4A
            ||json_decode($item['authority_json'],true)!==$snapshot)return false;
        vp3_profile_speech_source_pa4a($pdo,$item,true,false);

        $q=$pdo->prepare('SELECT recording_id FROM profile_visit_music_v1 WHERE arrival_item_id=? LIMIT 25');
        $q->execute([(int)$item['id']]);
        $saved=$q->fetchAll(PDO::FETCH_COLUMN);
        if(in_array($recording,$saved,true))return true;
        if(count($saved)>=25)return false;
        $pdo->prepare('INSERT INTO profile_visit_music_v1
            (arrival_item_id,source_event_id,owner_user_id,recording_id,reported_at_ms) VALUES (?,?,?,?,?)')
            ->execute([(int)$item['id'],$eventId,$owner,$recording,$now]);
        return true;
    });
}

/** The owner projection supplies a validated arrival. Recheck the current
 * publication and visitor audience without loading players or private history. */
function vp3_profile_visit_music_v1(PDO $pdo,array $item): array
{
    if(($item['kind']??'')!=='arrival'||(int)($item['source_event_id']??0)<1)return [];
    try {
        $q=$pdo->prepare('SELECT c.title,c.visibility,r.source_track_id,b.visibility AS backing_visibility,u.id,u.role
            FROM profile_visit_music_v1 m
            JOIN music_recordings_v1 r ON r.recording_id=m.recording_id AND r.archived_at IS NULL
            JOIN artist_workspaces_v181 w ON w.id=r.workspace_id AND w.artist_user_id=m.owner_user_id
            JOIN artist_catalog_tracks_v181 c ON c.id=r.catalog_track_id AND c.workspace_id=w.id AND c.is_published=1
            LEFT JOIN tracks b ON b.id=r.source_track_id AND b.workspace_id=w.id AND b.owner_user_id=m.owner_user_id AND b.is_published=1
            LEFT JOIN users u ON u.id=? AND u.is_active=1
            WHERE m.arrival_item_id=? AND m.source_event_id=? AND m.owner_user_id=?
              AND COALESCE(c.source_track_id,0)=COALESCE(r.source_track_id,0)
            ORDER BY m.reported_at_ms,m.recording_id LIMIT 25');
        $q->execute([(int)$item['visitor_user_id'],(int)$item['id'],(int)$item['source_event_id'],(int)$item['owner_user_id']]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(!$rows)return [];
        require_once __DIR__.'/music-discovery-profile-v1.php';
        $titles=[];
        foreach($rows as $row){
            $visitor=$row['id']?['id'=>(int)$row['id'],'role'=>$row['role']]:null;
            if(!music_song_metadata_v1_audience_allows($row['visibility'],$visitor))continue;
            if((int)$row['source_track_id']>0&&!music_song_metadata_v1_audience_allows((string)$row['backing_visibility'],$visitor))continue;
            $titles[]=vp3_music_discovery_text_v1($row['title'],100)?:'Untitled recording';
        }
        return array_values(array_unique($titles));
    } catch (Throwable $e) {
        // A rolling upgrade or missing optional music schema must not hide the arrival.
        return [];
    }
}
