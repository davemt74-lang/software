<?php
declare(strict_types=1);
require_once __DIR__.'/music-catalog.php';

function artist_music_v185_schema_ready(): bool
{
    return table_exists('artist_catalog_tracks_v181')
        && column_exists('artist_catalog_tracks_v181','album_id')
        && column_exists('artist_catalog_tracks_v181','description')
        && column_exists('artist_catalog_tracks_v181','genre')
        && column_exists('artist_catalog_tracks_v181','duration_seconds')
        && column_exists('artist_catalog_tracks_v181','track_number')
        && column_exists('artist_catalog_tracks_v181','cover_photo_id')
        && table_exists('artist_catalog_albums_v181')
        && column_exists('artist_catalog_albums_v181','cover_photo_id')
        && column_exists('artist_catalog_albums_v181','sort_order');
}

function artist_music_v185_ensure_schema(?PDO $pdo=null): void
{
    $pdo ??= db();
    if(!$pdo) throw new RuntimeException('Database connection is unavailable.');
    artist_workspace_v181_ensure_schema($pdo);
    $trackColumns=[
        'album_id'=>'BIGINT UNSIGNED NULL AFTER album',
        'description'=>"TEXT NOT NULL AFTER album_id",
        'genre'=>"VARCHAR(120) NOT NULL DEFAULT '' AFTER description",
        'duration_seconds'=>'INT UNSIGNED NULL AFTER genre',
        'track_number'=>'INT UNSIGNED NOT NULL DEFAULT 0 AFTER duration_seconds',
        'cover_photo_id'=>'BIGINT UNSIGNED NULL AFTER cover_path',
    ];
    foreach($trackColumns as $column=>$definition){if(!column_exists('artist_catalog_tracks_v181',$column))$pdo->exec("ALTER TABLE artist_catalog_tracks_v181 ADD COLUMN {$column} {$definition}");}
    if(!column_exists('artist_catalog_albums_v181','cover_photo_id'))$pdo->exec('ALTER TABLE artist_catalog_albums_v181 ADD COLUMN cover_photo_id BIGINT UNSIGNED NULL AFTER cover_path');
    if(!column_exists('artist_catalog_albums_v181','sort_order'))$pdo->exec('ALTER TABLE artist_catalog_albums_v181 ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER visibility');
    if(!artist_workspace_v181_index_exists($pdo,'artist_catalog_tracks_v181','idx_artist_track_album_v185'))$pdo->exec('ALTER TABLE artist_catalog_tracks_v181 ADD INDEX idx_artist_track_album_v185 (workspace_id,album_id,track_number,id)');
}

function artist_music_v185_owned_path(int $workspaceId,string $storedPath): ?string
{
    $prefix='/uploads/artist-music/'.$workspaceId.'/';
    if($workspaceId<1||$storedPath===''||!str_starts_with($storedPath,$prefix))return null;
    $base=realpath(STONEFELLOW_ROOT.'/uploads/artist-music/'.$workspaceId);$path=realpath(STONEFELLOW_ROOT.'/'.ltrim($storedPath,'/'));
    if(!$base||!$path||!is_file($path)||!str_starts_with($path,rtrim($base,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR))return null;
    return $path;
}

// File extensions and MIME detection alone do not distinguish protected copies.
function artist_music_v185_protected_file(string $path): bool
{
    $magic=@file_get_contents($path,false,null,0,4);
    return $magic===false || in_array($magic,['VP3M','VP3P','VP3B','VP3L','VP3U'],true);
}

/** Shared content validation; callers must establish their own upload provenance. */
function artist_music_v185_validate_audio_file(string $path,string $name): array
{
    global $config;
    if($path===''||!is_file($path)||!is_readable($path)||is_link($path))throw new RuntimeException('The audio file is unavailable.',422);
    $max=max(1,(int)($config['uploads']['max_artist_audio_bytes']??(256*1024*1024)));$size=(int)filesize($path);
    if($size<1||$size>$max)throw new RuntimeException('Audio file exceeds the configured music upload limit.',422);
    if(artist_music_v185_protected_file($path))throw new RuntimeException('Choose an original audio file. Protected copies belong in the player.',422);
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$allowedExt=['mp3','m4a','wav','ogg'];
    if(!in_array($ext,$allowedExt,true))throw new RuntimeException('Choose an MP3, M4A, WAV, or OGG file.',422);
    $allowedMime=['audio/mpeg','audio/mp4','audio/x-m4a','audio/wav','audio/x-wav','audio/vnd.wave','audio/ogg','application/ogg'];
    if(function_exists('finfo_open')){
        $f=finfo_open(FILEINFO_MIME_TYPE);
        if($f){$det=finfo_file($f,$path);finfo_close($f);$mime=is_string($det)?strtolower(trim($det)):'';if($mime===''||!in_array($mime,$allowedMime,true))throw new RuntimeException('The uploaded file is not recognized as supported audio.',422);}
    }
    return ['extension'=>$ext,'size'=>$size];
}

function artist_music_v185_store_audio(array $upload,int $workspaceId): string
{
    if($workspaceId<1)throw new RuntimeException('Music Workspace is required.',422);
    if(!$upload||(int)($upload['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return '';
    if((int)($upload['error']??UPLOAD_ERR_OK)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('Audio upload failed.',422);
    $validated=artist_music_v185_validate_audio_file((string)$upload['tmp_name'],(string)($upload['name']??''));$ext=$validated['extension'];
    $dir=STONEFELLOW_ROOT.'/uploads/artist-music/'.$workspaceId;
    if(!is_dir($dir)&&!mkdir($dir,0750,true)&&!is_dir($dir))throw new RuntimeException('Music audio storage is unavailable.',503);
    $root=STONEFELLOW_ROOT.'/uploads/artist-music';if(!is_file($root.'/.htaccess'))@file_put_contents($root.'/.htaccess',"Require all denied\nDeny from all\n");
    $filename='track-'.bin2hex(random_bytes(16)).'.'.$ext;$target=$dir.DIRECTORY_SEPARATOR.$filename;
    if(!move_uploaded_file((string)$upload['tmp_name'],$target))throw new RuntimeException('Audio file could not be stored.',503);
    @chmod($target,0640);return '/uploads/artist-music/'.$workspaceId.'/'.$filename;
}

function artist_music_v185_audio_is_referenced(int $workspaceId,string $storedPath): bool
{
    $pdo=db();if(!$pdo||$workspaceId<1||$storedPath===''||!table_exists('tracks')||!column_exists('tracks','workspace_id'))return false;
    try{
        if(table_exists('music_assets_v1')){
            $asset=$pdo->prepare('SELECT 1 FROM music_assets_v1 WHERE workspace_id=? AND stored_path=? LIMIT 1');
            $asset->execute([$workspaceId,$storedPath]);if($asset->fetchColumn())return true;
        }
        $catalog=$pdo->prepare('SELECT 1 FROM artist_catalog_tracks_v181 WHERE workspace_id=? AND audio_path=? LIMIT 1');$catalog->execute([$workspaceId,$storedPath]);if($catalog->fetchColumn())return true;
        $stmt=$pdo->prepare('SELECT 1 FROM tracks WHERE workspace_id=? AND audio_path=? LIMIT 1');$stmt->execute([$workspaceId,$storedPath]);return (bool)$stmt->fetchColumn();
    }catch(Throwable $e){return true;}
}

function artist_music_v185_delete_owned_audio(int $workspaceId,string $storedPath): void
{
    $path=artist_music_v185_owned_path($workspaceId,$storedPath);if(!$path)return;
    if(artist_music_v185_audio_is_referenced($workspaceId,$storedPath)){
        // Catalog save/delete can update the production backing later in the same
        // request. Recheck at shutdown: delete only if no preserved Studio track
        // still references the file after all transactional work has completed.
        register_shutdown_function(static function()use($workspaceId,$storedPath):void{
            try{if(!artist_music_v185_audio_is_referenced($workspaceId,$storedPath)){$resolved=artist_music_v185_owned_path($workspaceId,$storedPath);if($resolved)@unlink($resolved);}}catch(Throwable $e){}
        });
        return;
    }
    @unlink($path);
}

function artist_music_v185_album(PDO $pdo,int $workspaceId,int $id): ?array
{
    if($workspaceId<1||$id<1)return null;$stmt=$pdo->prepare('SELECT * FROM artist_catalog_albums_v181 WHERE id=? AND workspace_id=? LIMIT 1');$stmt->execute([$id,$workspaceId]);return $stmt->fetch()?:null;
}
function artist_music_v185_track(PDO $pdo,int $workspaceId,int $id): ?array
{
    if($workspaceId<1||$id<1)return null;$stmt=$pdo->prepare('SELECT * FROM artist_catalog_tracks_v181 WHERE id=? AND workspace_id=? LIMIT 1');$stmt->execute([$id,$workspaceId]);return $stmt->fetch()?:null;
}
function artist_music_v185_validate_photo(PDO $pdo,int $workspaceId,int $photoId): int
{
    if($photoId<1)return 0;$stmt=$pdo->prepare('SELECT 1 FROM artist_catalog_photos_v181 WHERE id=? AND workspace_id=? LIMIT 1');$stmt->execute([$photoId,$workspaceId]);if(!$stmt->fetchColumn())throw new RuntimeException('Choose a cover image from this Music Workspace Media Library.',422);return $photoId;
}
function artist_music_v185_validate_album(PDO $pdo,int $workspaceId,int $albumId): int
{
    if($albumId<1)return 0;if(!artist_music_v185_album($pdo,$workspaceId,$albumId))throw new RuntimeException('Choose an album from this Music Workspace.',422);return $albumId;
}
function artist_music_v185_albums(PDO $pdo,int $workspaceId,bool $includeDrafts=true): array
{
    $sql='SELECT a.*,(SELECT COUNT(*) FROM artist_catalog_tracks_v181 t WHERE t.workspace_id=a.workspace_id AND t.album_id=a.id) AS track_count FROM artist_catalog_albums_v181 a WHERE a.workspace_id=?';if(!$includeDrafts)$sql.=' AND a.is_published=1';$sql.=' ORDER BY a.sort_order ASC,a.release_date DESC,a.id DESC';$stmt=$pdo->prepare($sql);$stmt->execute([$workspaceId]);return $stmt->fetchAll()?:[];
}
function artist_music_v185_tracks(PDO $pdo,int $workspaceId,bool $includeDrafts=true,bool $includeArchived=false): array
{
    $metadata=table_exists('music_recordings_v1');
    $sql='SELECT t.*,a.title AS album_title,a.cover_photo_id AS album_cover_photo_id,'.($metadata?'CASE WHEN m.archived_at IS NULL THEN 0 ELSE 1 END':'0').' AS archived FROM artist_catalog_tracks_v181 t LEFT JOIN artist_catalog_albums_v181 a ON a.id=t.album_id AND a.workspace_id=t.workspace_id';
    if($metadata)$sql.=' LEFT JOIN music_recordings_v1 m ON m.catalog_track_id=t.id AND m.workspace_id=t.workspace_id';
    $sql.=' WHERE t.workspace_id=?';
    if(!$includeDrafts)$sql.=' AND t.is_published=1';
    if($metadata&&!$includeArchived)$sql.=' AND m.archived_at IS NULL';
    $sql.=' ORDER BY COALESCE(a.sort_order,999999),COALESCE(t.album_id,999999999),t.track_number ASC,t.updated_at DESC,t.id DESC';
    $stmt=$pdo->prepare($sql);$stmt->execute([$workspaceId]);return $stmt->fetchAll()?:[];
}
function artist_music_v185_can_view(array $row,?array $viewer): bool
{
    if((int)($row['is_published']??0)!==1)return false;return can_view_visibility((string)($row['visibility']??'members'),$viewer);
}
function artist_music_v185_workspace_viewer_can_access(PDO $pdo,array $row,?array $viewer): bool
{
    if(!$viewer)return false;$workspaceId=(int)($row['workspace_id']??0);if($workspaceId<1)return false;
    if(function_exists('music_workspace_resources_v330_can_access')){
        if(!music_workspace_resources_v330_can_access($pdo,$workspaceId,$viewer))return false;
        if(music_workspace_resources_v330_member_role($pdo,$workspaceId,(int)$viewer['id'])==='producer'){
            $sourceId=(int)($row['source_track_id']??0);if($sourceId<1)return false;
            $stmt=$pdo->prepare('SELECT * FROM tracks WHERE id=? AND workspace_id=? LIMIT 1');$stmt->execute([$sourceId,$workspaceId]);$source=$stmt->fetch();return $source&&music_workspace_resources_v330_can_manage_track($pdo,$source,$viewer);
        }
        return true;
    }
    return (int)($viewer['id']??0)===(int)($row['artist_user_id']??0)&&user_has_role('artist',$viewer);
}
function artist_music_v185_source_is_public(PDO $pdo,array $row,string $kind,?array $viewer): bool
{
    $sourceId=(int)($row[$kind==='album'?'source_album_id':'source_track_id']??0);if($sourceId<1)return true;
    $table=$kind==='album'?'albums':'tracks';$stmt=$pdo->prepare("SELECT workspace_id,is_published,visibility FROM {$table} WHERE id=? LIMIT 1");$stmt->execute([$sourceId]);$source=$stmt->fetch();
    if(!$source)return true;
    return (empty($source['workspace_id'])||(int)$source['workspace_id']===(int)$row['workspace_id'])&&(int)$source['is_published']===1&&can_view_visibility((string)$source['visibility'],$viewer);
}
function artist_music_v185_public_track(PDO $pdo,int $trackId,?array $viewer): ?array
{
    $stmt=$pdo->prepare('SELECT t.*,w.artist_user_id FROM artist_catalog_tracks_v181 t INNER JOIN artist_workspaces_v181 w ON w.id=t.workspace_id WHERE t.id=? LIMIT 1');$stmt->execute([$trackId]);$row=$stmt->fetch();if(!$row)return null;$workspaceAccess=artist_music_v185_workspace_viewer_can_access($pdo,$row,$viewer);if(!$workspaceAccess&&(!artist_music_v185_can_view($row,$viewer)||!artist_music_v185_source_is_public($pdo,$row,'track',$viewer)))return null;return $row;
}
function artist_music_v185_public_cover(PDO $pdo,string $kind,int $id,?array $viewer): ?array
{
    $stmt=$pdo->prepare($kind==='album'?'SELECT a.*,w.artist_user_id FROM artist_catalog_albums_v181 a INNER JOIN artist_workspaces_v181 w ON w.id=a.workspace_id WHERE a.id=? LIMIT 1':'SELECT t.*,w.artist_user_id FROM artist_catalog_tracks_v181 t INNER JOIN artist_workspaces_v181 w ON w.id=t.workspace_id WHERE t.id=? LIMIT 1');$stmt->execute([$id]);$row=$stmt->fetch();if(!$row)return null;
    $workspaceAccess=artist_music_v185_workspace_viewer_can_access($pdo,$row,$viewer);if(!$workspaceAccess&&(!artist_music_v185_can_view($row,$viewer)||!artist_music_v185_source_is_public($pdo,$row,$kind,$viewer)))return null;
    $photoId=(int)($row['cover_photo_id']??0);if($photoId<1&&$kind==='track'&&(int)($row['album_id']??0)>0){$a=$pdo->prepare('SELECT cover_photo_id FROM artist_catalog_albums_v181 WHERE id=? AND workspace_id=? LIMIT 1');$a->execute([(int)$row['album_id'],(int)$row['workspace_id']]);$photoId=(int)($a->fetchColumn()?:0);}if($photoId<1)return null;
    $path=artist_media_v182_resolve_photo_file($pdo,(int)$row['workspace_id'],$photoId);return $path?['path'=>$path,'workspace_id'=>(int)$row['workspace_id']]:null;
}

function artist_music_v185_resolve_audio(PDO $pdo,array $track): ?string
{
    $workspaceId=(int)$track['workspace_id'];$stored=(string)($track['audio_path']??'');
    $native=artist_music_v185_owned_path($workspaceId,$stored);if($native)return $native;
    $sourceId=(int)($track['source_track_id']??0);if($sourceId<1)return null;
    $stmt=$pdo->prepare('SELECT audio_path FROM tracks WHERE id=? AND workspace_id=? LIMIT 1');$stmt->execute([$sourceId,$workspaceId]);
    if((string)$stmt->fetchColumn()!==$stored)return null;
    foreach(['/uploads/audio/','/audio/'] as $prefix){if(!str_starts_with($stored,$prefix))continue;$base=realpath(STONEFELLOW_ROOT.$prefix);$file=realpath(STONEFELLOW_ROOT.$stored);if($base&&$file&&is_file($file)&&str_starts_with($file,rtrim($base,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR))return $file;}
    return null;
}
