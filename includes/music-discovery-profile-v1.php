<?php
declare(strict_types=1);

/** Public music projections. No private Chat, Agent, research or provider runtime
 * is loaded here: profile.php uses this same bounded canonical reader. */
require_once __DIR__.'/music-song-metadata-v1.php';
require_once __DIR__.'/music-media.php';

function vp3_music_discovery_fields_v1(array $input,array $fields): void
{if(array_diff(array_keys($input),$fields))throw new RuntimeException('Unsupported discovery field.',422);}

function vp3_music_discovery_integer_v1(mixed $value,int $min=0): int
{if(!is_int($value)||$value<$min||$value>9007199254740991)throw new RuntimeException('Choose an exact music destination.',422);return $value;}

function vp3_music_discovery_text_v1(mixed $value,int $max=190): string
{return is_string($value)?mb_substr(trim(preg_replace('/[\p{Cc}\p{Cf}<>]+/u',' ',strip_tags($value))??''),0,$max):'';}

function vp3_music_discovery_empty_page_v1(): array
{return ['items'=>[],'next_after'=>null,'has_more'=>false,'scanned'=>0];}

function vp3_music_discovery_profile_ready_v1(PDO $pdo): bool
{
    try{
        foreach([
            'users'=>'id,is_active,display_name','user_profiles'=>'user_id,username,is_public',
            'artist_workspaces_v181'=>'id,artist_user_id',
            'artist_catalog_albums_v181'=>'id,workspace_id,source_album_id,title,release_date,cover_path,cover_photo_id,is_published,visibility',
            'artist_catalog_tracks_v181'=>'id,workspace_id,source_track_id,album_id,title,genre,track_number,duration_seconds,cover_path,cover_photo_id,audio_path,is_published,visibility',
            'music_recordings_v1'=>'recording_id,workspace_id,catalog_track_id,source_track_id,work_id,current_asset_id,revision,archived_at',
            'music_works_v1'=>'work_id,workspace_id','music_assets_v1'=>'asset_id,workspace_id,recording_id,stored_path',
        ] as $table=>$columns)$pdo->query('SELECT '.$columns.' FROM '.$table.' WHERE 1=0');
        return true;
    }catch(PDOException $error){
        $state=(string)($error->errorInfo[0]??$error->getCode());
        if(in_array($state,['42S02','42S22'],true)||($state==='HY000'&&(str_contains($error->getMessage(),'no such table:')||str_contains($error->getMessage(),'no such column:'))))return false;
        throw $error;
    }
}

/** Return only a currently public exact profile/workspace identity. */
function vp3_music_discovery_artist_v1(PDO $pdo,int $workspaceId,?array $viewer=null,bool $ownerPreview=false): ?array
{
    $q=$pdo->prepare('SELECT w.id AS workspace_id,w.artist_user_id,u.display_name,u.is_active,p.username,p.is_public
        FROM artist_workspaces_v181 w JOIN users u ON u.id=w.artist_user_id
        JOIN user_profiles p ON p.user_id=u.id WHERE w.id=?');$q->execute([$workspaceId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||(int)$row['is_active']!==1||((int)$row['is_public']!==1&&(!$ownerPreview||(int)($viewer['id']??0)!==(int)$row['artist_user_id'])))return null;
    $name=(string)$row['username'];
    if(!preg_match('/\A[a-z0-9](?:[a-z0-9._-]{1,58}[a-z0-9])?\z/D',$name)
        ||(function_exists('profile_username_valid')&&!profile_username_valid($name)))return null;
    $q=$pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE artist_user_id=? ORDER BY id LIMIT 2');$q->execute([(int)$row['artist_user_id']]);
    if(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))!==[(int)$row['workspace_id']])return null;
    return ['kind'=>'vp3_artist','workspace_id'=>(int)$row['workspace_id'],'artist_user_id'=>(int)$row['artist_user_id'],
        'name'=>vp3_music_discovery_text_v1($row['display_name'])?:'Artist','profile_url'=>url('/'.rawurlencode($name))];
}

function vp3_music_discovery_destination_v1(array $artist,string $kind,int $id): string
{
    if(!in_array($kind,['album','track'],true)||$id<1)throw new LogicException('Invalid canonical music destination.');
    return $artist['profile_url'].'?music_'.$kind.'='.$id.'#music-'.$kind.'-'.$id;
}

function vp3_music_discovery_audience_v1(array $row,?array $viewer): bool
{return (int)($row['is_published']??0)===1&&music_song_metadata_v1_audience_allows((string)($row['visibility']??'private'),$viewer);}

function vp3_music_discovery_viewer_v1(PDO $pdo,?array $viewer): ?array
{
    if($viewer===null)return null;
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([(int)($viewer['id']??0)]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_music_discovery_album_v1(PDO $pdo,array $artist,int $id,?array $viewer): ?array
{
    if($id<1)return null;
    $q=$pdo->prepare('SELECT * FROM artist_catalog_albums_v181 WHERE id=? AND workspace_id=?');$q->execute([$id,$artist['workspace_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!vp3_music_discovery_audience_v1($row,$viewer))return null;
    $source=(int)($row['source_album_id']??0);
    if($source>0){
        $q=$pdo->prepare('SELECT * FROM albums WHERE id=? AND workspace_id=?');$q->execute([$source,$artist['workspace_id']]);$backing=$q->fetch(PDO::FETCH_ASSOC);
        if(!$backing||!vp3_music_discovery_audience_v1($backing,$viewer))return null;
        $q=$pdo->prepare('SELECT id FROM artist_catalog_albums_v181 WHERE source_album_id=? ORDER BY id LIMIT 2');$q->execute([$source]);
        $mapped=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));if($mapped!==[$id])return null;
    }
    $cover=null;
    if((int)($row['cover_photo_id']??0)>0)$cover=url('/artist-music-image.php?type=album&id='.$id);
    elseif(trim((string)($row['cover_path']??''))!=='')$cover=url('/content-image.php?type=artist_album&id='.$id);
    $date=(string)($row['release_date']??'');if(!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D',$date)||$date==='0000-00-00')$date=null;
    return ['id'=>$id,'title'=>vp3_music_discovery_text_v1($row['title'])?:'Untitled album','release_date'=>$date,
        'cover_url'=>$cover,'profile_url'=>vp3_music_discovery_destination_v1($artist,'album',$id)];
}

/** Exact canonical identity first; metadata is never inferred from a title.
 * Public, still-bound recordings with absent bytes may explain unavailability. */
function vp3_music_discovery_recording_v1(PDO $pdo,array $artist,int $id,?array $viewer,?array $chatScope=null): ?array
{
    $wid=$artist['workspace_id'];$q=$pdo->prepare('SELECT * FROM artist_catalog_tracks_v181 WHERE id=? AND workspace_id=?');$q->execute([$id,$wid]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!vp3_music_discovery_audience_v1($row,$viewer))return null;
    $metadata=music_song_metadata_v1_row($pdo,$wid,$id);
    if(!$metadata||!empty($metadata['archived_at'])||(int)($metadata['source_track_id']??0)!==(int)($row['source_track_id']??0))return null;
    $q=$pdo->prepare('SELECT work_id FROM music_works_v1 WHERE work_id=? AND workspace_id=?');$q->execute([$metadata['work_id'],$wid]);if(!$q->fetchColumn())return null;
    $source=(int)($row['source_track_id']??0);$backing=null;$reason=null;
    if($source>0){
        $q=$pdo->prepare('SELECT * FROM tracks WHERE id=? AND workspace_id=?');$q->execute([$source,$wid]);$backing=$q->fetch(PDO::FETCH_ASSOC);
        if(!$backing||!vp3_music_discovery_audience_v1($backing,$viewer)||(int)($backing['owner_user_id']??0)!==$artist['artist_user_id'])return null;
        $q=$pdo->prepare('SELECT id FROM artist_catalog_tracks_v181 WHERE source_track_id=? ORDER BY id LIMIT 2');$q->execute([$source]);
        if(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))!==[$id])return null;
        if((string)($backing['audio_path']??'')!==(string)$row['audio_path'])$reason='The recording and its listening master need review.';
    }
    $player=$source>0?$source:1000000000+$id;if($player>9007199254740991)return null;
    $q=$pdo->prepare('SELECT stored_path FROM music_assets_v1 WHERE asset_id=? AND recording_id=? AND workspace_id=?');
    $q->execute([$metadata['current_asset_id'],$metadata['recording_id'],$wid]);$stored=$q->fetchColumn();
    if(!is_string($stored)||$stored===''||$stored!==(string)$row['audio_path'])$reason='The current recording file is unavailable.';
    $path=$reason===null?music_media_local_path($stored):null;
    if($source<1&&is_string($stored)&&!str_starts_with($stored,'/uploads/artist-music/'.$wid.'/'))$path=null;
    if($path===null||music_media_mime($path,'audio')===null)$reason??='The current recording file is unavailable.';
    $album=vp3_music_discovery_album_v1($pdo,$artist,(int)($row['album_id']??0),$viewer);
    $cover=null;
    if((int)($row['cover_photo_id']??0)>0)$cover=url('/artist-music-image.php?type=track&id='.$id);
    elseif($album!==null&&$album['cover_url']!==null)$cover=$album['cover_url'];
    elseif(trim((string)($row['cover_path']??''))!==''&&(int)($row['album_id']??0)===0)$cover=url('/media.php?track='.$player.'&type=cover');
    $revision=null;
    if($chatScope!==null&&$reason===null){
        $native=vp3_music_chat_native_item_v1($pdo,$chatScope,(string)$player);
        if($native===null)$reason='This recording is no longer available for playback.';
        else $revision=$native['native_revision'];
    }
    $seconds=(int)($row['duration_seconds']??0);
    return ['catalog_track_id'=>$id,'recording_id'=>$metadata['recording_id'],'source_id'=>(string)$player,
        'title'=>vp3_music_discovery_text_v1($row['title'])?:'Untitled recording','album'=>$album,
        'track_number'=>max(0,(int)($row['track_number']??0)),'genre'=>vp3_music_discovery_text_v1($row['genre']??'',120),
        'duration_seconds'=>$seconds>0?$seconds:null,'cover_url'=>$cover,'native_revision'=>$revision,
        'available'=>$reason===null,'reason'=>$reason,'profile_url'=>vp3_music_discovery_destination_v1($artist,'track',$id),
        'track_url'=>url('/track.php?id='.$player),'audio_url'=>$reason===null?url('/media.php?track='.$player.'&type=audio'):null];
}

/** An album cursor is an address, not publication or playback authority. Its
 * last-scanned row can be filtered out; only the same current album tuple is
 * read, and no title or other unpublished metadata is returned. */
function vp3_music_discovery_album_cursor_v1(PDO $pdo,array $artist,int $albumId,int $id): array
{
    $q=$pdo->prepare('SELECT id,track_number FROM artist_catalog_tracks_v181 WHERE id=? AND workspace_id=? AND album_id=?');
    $q->execute([$id,$artist['workspace_id'],$albumId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('The album continuation changed. Open the album again.',409);
    return ['id'=>(int)$row['id'],'track_number'=>max(0,(int)($row['track_number']??0))];
}

/** Current-row keyset scan. Album order preserves track_number then id; global
 * pages use id. A filtered page may be empty while its address advances. */
function vp3_music_discovery_page_v1(PDO $pdo,array $artist,?array $viewer,string $kind,int $after,?int $albumId=null,?array $chatScope=null,?array &$cursorState=null): array
{
    $isAlbum=$kind==='albums';if(!$isAlbum&&$kind!=='recordings')throw new LogicException('Invalid music page kind.');
    $table=$isAlbum?'artist_catalog_albums_v181':'artist_catalog_tracks_v181';$limit=$isAlbum?20:25;
    $cursorState=null;$sql='SELECT id FROM '.$table.' WHERE workspace_id=?';$args=[$artist['workspace_id']];$order='id ASC';
    if(!$isAlbum&&$albumId!==null){
        $sql.=' AND album_id=?';$args[]=$albumId;$number='CASE WHEN track_number>0 THEN track_number ELSE 0 END';$order=$number.' ASC,id ASC';
        if($after>0){$cursorState=vp3_music_discovery_album_cursor_v1($pdo,$artist,$albumId,$after);
            $sql.=' AND ('.$number.'>? OR ('.$number.'=? AND id>?))';array_push($args,$cursorState['track_number'],$cursorState['track_number'],$after);}
    }else{$sql.=' AND id>?';$args[]=$after;}
    $q=$pdo->prepare($sql.' ORDER BY '.$order.' LIMIT 201');
    foreach($args as $index=>$value)$q->bindValue($index+1,$value,PDO::PARAM_INT);
    $q->execute();$rows=$q->fetchAll(PDO::FETCH_COLUMN);
    $items=[];$scanned=0;$last=null;
    foreach(array_slice($rows,0,200) as $raw){
        $last=(int)$raw;++$scanned;$item=$isAlbum?vp3_music_discovery_album_v1($pdo,$artist,$last,$viewer)
            :vp3_music_discovery_recording_v1($pdo,$artist,$last,$viewer,$chatScope);
        if($item!==null&&$albumId!==null&&($item['album']['id']??null)!==$albumId)throw new RuntimeException('Album membership changed while loading. Open it again.',409);
        if($item!==null)$items[]=$item;
        if(count($items)===$limit)break;
    }
    if($cursorState!==null&&vp3_music_discovery_album_cursor_v1($pdo,$artist,$albumId,$after)!==$cursorState)throw new RuntimeException('Album order changed while loading. Open it again.',409);
    $more=$last!==null&&$scanned<count($rows);
    return ['items'=>$items,'next_after'=>$more?$last:null,'has_more'=>$more,'scanned'=>$scanned];
}

/** Recheck the whole composed page after later candidates were read. */
function vp3_music_discovery_verify_page_v1(PDO $pdo,array $artist,?array $viewer,array $page,string $kind,?array $chatScope=null): void
{
    foreach($page['items'] as $item){
        $fresh=$kind==='albums'?vp3_music_discovery_album_v1($pdo,$artist,$item['id'],$viewer)
            :vp3_music_discovery_recording_v1($pdo,$artist,$item['catalog_track_id'],$viewer,$chatScope);
        if($fresh!==$item)throw new RuntimeException('This music page changed while loading. Open it again.',409);
    }
}

/** Server-only profile seam: input targets are bounded integer identities. */
function vp3_music_discovery_profile_page_v1(PDO $pdo,array $profile,?array $viewer,array $input=[]): array
{
    vp3_music_discovery_fields_v1($input,['album_id','track_id','albums_after','tracks_after','allow_owner_preview']);
    $albumId=array_key_exists('album_id',$input)?vp3_music_discovery_integer_v1($input['album_id'],1):null;
    $trackId=array_key_exists('track_id',$input)?vp3_music_discovery_integer_v1($input['track_id'],1):null;
    if($albumId!==null&&$trackId!==null)throw new RuntimeException('Choose one exact profile music destination.',422);
    $albumsAfter=vp3_music_discovery_integer_v1(array_key_exists('albums_after',$input)?$input['albums_after']:0);$tracksAfter=vp3_music_discovery_integer_v1(array_key_exists('tracks_after',$input)?$input['tracks_after']:0);
    $preview=array_key_exists('allow_owner_preview',$input)?$input['allow_owner_preview']:false;if(!is_bool($preview))throw new RuntimeException('Invalid profile preview.',422);
    if(!vp3_music_discovery_profile_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable canonical music discovery.',503);
    $viewer=vp3_music_discovery_viewer_v1($pdo,$viewer);
    $q=$pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE artist_user_id=? ORDER BY id LIMIT 2');$q->execute([(int)($profile['user_id']??0)]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
    $artist=count($ids)===1?vp3_music_discovery_artist_v1($pdo,(int)$ids[0],$viewer,$preview):null;
    if($artist===null||$artist['profile_url']!==url('/'.rawurlencode((string)($profile['username']??''))))throw new RuntimeException('This public artist is unavailable.',404);
    $album=$albumId===null?null:vp3_music_discovery_album_v1($pdo,$artist,$albumId,$viewer);
    $exact=$trackId===null?null:vp3_music_discovery_recording_v1($pdo,$artist,$trackId,$viewer);
    $albums=vp3_music_discovery_page_v1($pdo,$artist,$viewer,'albums',$albumsAfter);
    $recordingsCursor=null;
    $recordings=$albumId!==null&&$album===null?vp3_music_discovery_empty_page_v1():vp3_music_discovery_page_v1($pdo,$artist,$viewer,'recordings',$tracksAfter,$albumId,null,$recordingsCursor);
    // Exact targets are independent of the initial-page cap. Replace the last
    // ordinary item rather than exceed the public page's documented bound.
    $pinnedAlbum=$album??($exact['album']??null);
    if($pinnedAlbum!==null&&!in_array($pinnedAlbum['id'],array_column($albums['items'],'id'),true)){
        if(count($albums['items'])===20){array_pop($albums['items']);$albums['has_more']=true;$albums['next_after']=$albums['items']?(int)end($albums['items'])['id']:0;}
        $albums['items'][]=$pinnedAlbum;
    }
    if($exact!==null&&!in_array($trackId,array_column($recordings['items'],'catalog_track_id'),true)){
        if(count($recordings['items'])===25){array_pop($recordings['items']);$recordings['has_more']=true;$recordings['next_after']=$recordings['items']?(int)end($recordings['items'])['catalog_track_id']:0;}
        $recordings['items'][]=$exact;
    }
    $fresh=vp3_music_discovery_artist_v1($pdo,$artist['workspace_id'],$viewer,$preview);
    if($fresh!==$artist||vp3_music_discovery_viewer_v1($pdo,$viewer)!==$viewer)throw new RuntimeException('The artist profile or viewing access changed while loading.',409);
    vp3_music_discovery_verify_page_v1($pdo,$artist,$viewer,$albums,'albums');vp3_music_discovery_verify_page_v1($pdo,$artist,$viewer,$recordings,'recordings');
    if($recordingsCursor!==null&&vp3_music_discovery_album_cursor_v1($pdo,$artist,$albumId,$tracksAfter)!==$recordingsCursor)throw new RuntimeException('Album order changed while loading. Open it again.',409);
    if($album!==null&&vp3_music_discovery_album_v1($pdo,$artist,$albumId,$viewer)!==$album)throw new RuntimeException('This album changed while loading.',409);
    if(vp3_music_discovery_artist_v1($pdo,$artist['workspace_id'],$viewer,$preview)!==$artist||vp3_music_discovery_viewer_v1($pdo,$viewer)!==$viewer)throw new RuntimeException('The artist profile or viewing access changed while loading.',409);
    $target=['kind'=>$albumId!==null?'album':($trackId!==null?'track':null),'id'=>$albumId??$trackId,'available'=>$albumId!==null?$album!==null:($trackId===null||$exact!==null)];
    return ['artist'=>$artist,'album'=>$album,'albums'=>$albums,'recordings'=>$recordings,'target'=>$target,
        'notice'=>$target['available']?null:'That exact music item is no longer available on this profile.'];
}
