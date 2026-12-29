<?php
declare(strict_types=1);

require_once __DIR__.'/music-song-metadata-v1.php';
require_once __DIR__.'/music-workspace-resources-v330.php';
require_once __DIR__.'/artist-music-v185.php';
require_once __DIR__.'/artist-media-v182.php';
require_once __DIR__.'/music-import-upload-limits-v1.php';

const MUSIC_INTAKE_PROTOCOL_V1='vp3_music_intake_v1';

class MusicIntakeUpgradeRequiredV1 extends RuntimeException
{public function __construct(){parent::__construct('Install the Music Intake database upgrade before adding songs.',503);}}

function music_intake_schema_v1(PDO $pdo): void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$id=$mysql?'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';$text=$mysql?'LONGTEXT':'TEXT';
    $tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $indexes=$mysql?',INDEX intake_scope_sequence_v1(workspace_id,user_id,sequence),INDEX intake_scope_batch_v1(workspace_id,user_id,batch_id,sequence),INDEX intake_cleanup_v1(workspace_id,user_id,cleaned_at,expires_at)':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_intake_sessions_v1 (
        sequence {$id},session_id CHAR(32) NOT NULL UNIQUE,workspace_id BIGINT NOT NULL,user_id BIGINT NOT NULL,
        batch_id CHAR(36) NOT NULL,item_id CHAR(36) NOT NULL,manifest_hash CHAR(64) NOT NULL,manifest_json {$text} NOT NULL,
        status VARCHAR(16) NOT NULL,assets_json {$text} NOT NULL,receipt_json {$text} NULL,reserved_bytes BIGINT NOT NULL,
        created_at DATETIME NOT NULL,updated_at DATETIME NOT NULL,expires_at BIGINT NOT NULL,cleaned_at DATETIME NULL,fault VARCHAR(64) NULL,
        UNIQUE(workspace_id,user_id,item_id){$indexes}
    ){$tail}");
    if(!$mysql)foreach(['intake_scope_sequence_v1'=>'workspace_id,user_id,sequence','intake_scope_batch_v1'=>'workspace_id,user_id,batch_id,sequence','intake_cleanup_v1'=>'workspace_id,user_id,cleaned_at,expires_at'] as $name=>$columns)$pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON music_intake_sessions_v1('.$columns.')');
}

function music_intake_ready_v1(PDO $pdo): bool
{
    if(!music_song_metadata_v1_schema_ready($pdo))return false;
    try{$pdo->query('SELECT sequence,session_id,workspace_id,user_id,batch_id,item_id,manifest_hash,manifest_json,status,assets_json,receipt_json,reserved_bytes,created_at,updated_at,expires_at,cleaned_at,fault FROM music_intake_sessions_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function music_intake_fields_v1(array $input,array $allowed): void
{if(array_diff(array_keys($input),$allowed))throw new RuntimeException('Unsupported song intake field.',422);}

function music_intake_encode_v1(mixed $value): string
{
    $sort=static function(mixed $value)use(&$sort):mixed{if(!is_array($value))return $value;if(!array_is_list($value))ksort($value,SORT_STRING);return array_map($sort,$value);};
    return json_encode($sort($value),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}

function music_intake_decode_v1(string $json): array
{
    if(strlen($json)>4194304)throw new RuntimeException('Saved intake state exceeds its supported size.',409);
    try{$value=json_decode($json,true,24,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('Saved intake state is unavailable.',409);}
    if(!is_array($value)||array_is_list($value))throw new RuntimeException('Saved intake state is unavailable.',409);return $value;
}

function music_intake_scope_v1(PDO $pdo,array $user,int $workspaceId,bool $lock=false): array
{
    $id=(int)($user['id']??0);
    if($id<1||$workspaceId<1||$workspaceId>2147483647||(function_exists('db')&&db()!==$pdo))throw new RuntimeException('Choose your current Music Workspace.',403);
    $folderKey=$user['music_folder_key']??null;
    if($folderKey instanceof MusicFolderKeyV1)$folderKey->check($pdo,$id,$workspaceId,$lock);
    elseif(function_exists('current_user')){$viewer=current_user();if(!$viewer||(int)$viewer['id']!==$id)throw new RuntimeException('Your signed-in account changed.',403);}
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Song intake requires the signed-in workspace manager.',403);
    $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1'.$suffix);$q->execute([$id]);$live=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT * FROM artist_workspaces_v181 WHERE id=?'.$suffix);$q->execute([$workspaceId]);$workspace=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||!has_permission('account.access',$live)||!$workspace||!music_workspace_resources_v330_workspace_enabled($pdo,$workspaceId))throw new RuntimeException('This Music Workspace is unavailable with current access.',403);
    if($lock){$q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.$suffix);$q->execute([(int)$workspace['artist_user_id']]);if(!$q->fetchColumn())throw new RuntimeException('Workspace owner access changed.',403);
        $q=$pdo->prepare('SELECT team_role FROM artist_team_members WHERE artist_user_id=? AND member_user_id=?'.$suffix);$q->execute([(int)$workspace['artist_user_id'],$id]);$q->fetchAll();}
    music_song_metadata_v1_require_manager($pdo,$workspaceId,$live);
    if(!music_intake_ready_v1($pdo))throw new MusicIntakeUpgradeRequiredV1();
    if($folderKey instanceof MusicFolderKeyV1)$live['music_folder_key']=$folderKey;
    return ['user'=>$live,'owner_user_id'=>$id,'workspace'=>['id'=>$workspaceId,'name'=>(string)$workspace['workspace_name']]];
}

function music_intake_response_v1(array $scope,array $body): array
{return ['ok'=>true,'protocol'=>MUSIC_INTAKE_PROTOCOL_V1,'owner_user_id'=>$scope['owner_user_id'],'workspace'=>$scope['workspace']]+$body;}

/** Keep canonical workspace serialization, but observe independently committed
 * access changes at the final guard instead of an earlier InnoDB read snapshot.
 * This isolation applies only to this owned intake transaction. */
function music_intake_transaction_v1(PDO $pdo,int $workspaceId,array $user,callable $write): mixed
{
    if($pdo->inTransaction())throw new RuntimeException('Use intake outside another uncommitted transaction.',409);
    if($workspaceId<1)throw new RuntimeException('Music Workspace is required.',422);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return music_catalog_transaction($pdo,$workspaceId,function()use($pdo,$workspaceId,$user,$write):mixed{
        $result=$write();
        music_intake_scope_v1($pdo,$user,$workspaceId,true);
        return $result;
    });
}

function music_intake_limits_v1(): array
{
    global $config;
    $configured=max(65536,min(8*1024*1024,(int)($config['uploads']['music_intake_chunk_bytes']??8*1024*1024)));
    $chunk=vp3_music_import_safe_chunk_v1($configured,(string)ini_get('upload_max_filesize'),(string)ini_get('post_max_size'));
    $chunk=intdiv($chunk,65536)*65536;
    return ['chunk_bytes'=>$chunk,
        'master_max_bytes'=>max(1,min(1024*1024*1024,(int)($config['uploads']['max_artist_audio_bytes']??256*1024*1024))),
        'artwork_max_bytes'=>max(1,min(32*1024*1024,(int)($config['uploads']['max_image_bytes']??8*1024*1024))),
        'project_max_bytes'=>max(64*1024*1024,min(8*1024*1024*1024,(int)($config['uploads']['max_stem_package_bytes']??2*1024*1024*1024))),
        'max_batch_items'=>30,'max_active_sessions'=>60,'max_active_bytes'=>2*1024*1024*1024,'lease_seconds'=>7*86400];
}

function music_intake_uuid_v1(mixed $value,string $label): string
{
    if(!is_string($value)||!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD',$value))throw new RuntimeException('Choose a stable '.$label.' identifier.',422);return strtolower($value);
}

function music_intake_session_id_v1(mixed $value): string
{if(!is_string($value)||!preg_match('/\A[a-f0-9]{32}\z/D',$value))throw new RuntimeException('Choose the exact saved intake session.',422);return $value;}

function music_intake_descriptor_v1(mixed $input,string $key,array $limits): array
{
    if(!is_array($input)||array_is_list($input))throw new RuntimeException('Choose a valid '.$key.' file.',422);
    music_intake_fields_v1($input,$key==='project'?['name','size','fingerprint','chunk_bytes']:['key','name','size','fingerprint','chunk_bytes']);
    if($key!=='project'&&($input['key']??null)!==$key)throw new RuntimeException('Keep each file attached to its original role.',422);
    $name=music_song_metadata_v1_text($input['name']??null,220,'File name');
    if($name===''||preg_match('/[\x00-\x1f\x7f\/\\\\]/u',$name))throw new RuntimeException('Use a file name without directories or control characters.',422);
    $formats=match($key){'master'=>['mp3','m4a','wav','ogg'],'artwork'=>['jpg','jpeg','png','webp'],default=>['zip']};
    if(!in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),$formats,true))throw new RuntimeException('Choose a supported '.$key.' file format.',422);
    $size=$input['size']??null;$chunk=$input['chunk_bytes']??null;$fingerprint=$input['fingerprint']??null;
    if(!is_int($size)||$size<1||$size>$limits[$key.'_max_bytes'])throw new RuntimeException('The '.$key.' file exceeds the supported upload limit.',413);
    if(!is_int($chunk)||$chunk<65536||$chunk!==$limits['chunk_bytes'])throw new RuntimeException('The hosting upload limit changed. Probe again and start a new file fingerprint.',409);
    if(!is_string($fingerprint)||!preg_match('/\A[a-f0-9]{64}\z/D',$fingerprint))throw new RuntimeException('Compute the file content fingerprint before starting.',422);
    return ($key==='project'?[]:['key'=>$key])+['name'=>$name,'size'=>$size,'fingerprint'=>$fingerprint,'chunk_bytes'=>$chunk];
}

function music_intake_manifest_v1(array $input,array $limits): array
{
    music_intake_fields_v1($input,['batch_id','item_id','title','album_id','duration_seconds','assets','project']);
    if($limits['chunk_bytes']<65536)throw new RuntimeException('PHP upload limits are too small for resumable music uploads.',503);
    $title=music_song_metadata_v1_text($input['title']??null,190,'Song title');$album=$input['album_id']??0;$duration=$input['duration_seconds']??0;
    if($title===''||!is_int($album)||$album<0||$album>2147483647||!is_int($duration)||$duration<0||$duration>4294967295)throw new RuntimeException('Choose a title, workspace album and valid duration for this song.',422);
    $assets=$input['assets']??null;if(!is_array($assets)||!array_is_list($assets)||!$assets||count($assets)>2)throw new RuntimeException('Choose one listening master and optional artwork.',422);
    $byKey=[];foreach($assets as $asset){$key=is_array($asset)?($asset['key']??null):null;if(!in_array($key,['master','artwork'],true)||isset($byKey[$key]))throw new RuntimeException('Assign one file to each original song role.',422);$byKey[$key]=music_intake_descriptor_v1($asset,$key,$limits);}
    if(!isset($byKey['master']))throw new RuntimeException('Choose a listening master for this song.',422);
    $ordered=[$byKey['master']];if(isset($byKey['artwork']))$ordered[]=$byKey['artwork'];
    return ['batch_id'=>music_intake_uuid_v1($input['batch_id']??null,'batch'),'item_id'=>music_intake_uuid_v1($input['item_id']??null,'item'),
        'title'=>$title,'album_id'=>$album,'duration_seconds'=>$duration,'assets'=>$ordered,
        'project'=>($input['project']??null)===null?null:music_intake_descriptor_v1($input['project'],'project',$limits)];
}

function music_intake_fingerprint_v1(int $size,int $chunk,array $hashes): string
{
    if($size<1||$chunk<65536||count($hashes)!==intdiv($size+$chunk-1,$chunk))throw new RuntimeException('Uploaded chunk evidence is incomplete.',409);
    foreach($hashes as $hash)if(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))throw new RuntimeException('Uploaded chunk evidence is unavailable.',409);
    return hash('sha256',"vp3-file-v1\n".$size."\n".$chunk."\n".implode("\n",$hashes));
}

function music_intake_row_v1(PDO $pdo,array $scope,string $id,bool $lock=false): array
{
    $q=$pdo->prepare('SELECT * FROM music_intake_sessions_v1 WHERE session_id=? AND workspace_id=? AND user_id=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$id,$scope['workspace']['id'],$scope['owner_user_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)throw new RuntimeException('This saved intake item is unavailable.',404);
    $manifest=music_intake_decode_v1($row['manifest_json']);
    if(!hash_equals($row['manifest_hash'],hash('sha256',music_intake_encode_v1($manifest)))||($manifest['batch_id']??null)!==$row['batch_id']||($manifest['item_id']??null)!==$row['item_id'])throw new RuntimeException('The saved intake association changed.',409);
    return $row;
}

/** Paths are derived from server IDs, never from file names or request paths. */
function music_intake_directory_v1(array $row,bool $create=true): string
{
    $id=music_intake_session_id_v1($row['session_id']);$uid=(int)$row['user_id'];$wid=(int)$row['workspace_id'];
    if($uid<1||$wid<1)throw new RuntimeException('The saved staging identity is unavailable.',409);
    $root=rtrim(STONEFELLOW_ROOT,'/');$parts=['private','music-intake-v1','u'.$uid,'w'.$wid,$id];$path=$root;
    foreach($parts as $part){$path.='/'.$part;if(is_link($path))throw new RuntimeException('Staging storage requires a local directory.',503);
        if($create&&!is_dir($path)&&!mkdir($path,0700)&&!is_dir($path))throw new RuntimeException('Music intake staging storage is unavailable.',503);}
    if($create){$private=$root.'/private/music-intake-v1';if(!is_file($private.'/.htaccess'))file_put_contents($private.'/.htaccess',"Require all denied\nDeny from all\n");}
    return $path;
}

function music_intake_lock_v1(array $row): mixed
{
    $path=music_intake_directory_v1($row).'/.lock';if(is_link($path))throw new RuntimeException('The intake lock is unavailable.',503);
    $lock=fopen($path,'c+b');if(!$lock)throw new RuntimeException('The intake lock is unavailable.',503);@chmod($path,0600);
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new RuntimeException('This upload is busy in another request. Read its saved progress and retry.',423);}return $lock;
}

function music_intake_assert_lock_v1(mixed $lock,array $row): void
{
    $path=music_intake_directory_v1($row,false).'/.lock';
    if(!is_resource($lock)||get_resource_type($lock)!=='stream'||(stream_get_meta_data($lock)['uri']??null)!==$path||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Use the exact locked intake session.',409);
    $opened=fstat($lock);$current=lstat($path);if(!$opened||!$current||is_link($path)||$opened['ino']!==$current['ino']||$opened['dev']!==$current['dev'])throw new RuntimeException('The intake lock changed.',409);
}

function music_intake_state_v1(array $row): array
{
    $manifest=music_intake_decode_v1($row['manifest_json']);$state=music_intake_decode_v1($row['assets_json']);
    foreach($manifest['assets'] as $asset){$key=$asset['key'];$s=$state[$key]??null;
        if(!is_array($s)||!is_int($s['received_chunks']??null)||!is_int($s['received_bytes']??null)||!is_array($s['hashes']??null)||!array_is_list($s['hashes'])
            ||$s['received_chunks']<0||$s['received_chunks']>intdiv($asset['size']+$asset['chunk_bytes']-1,$asset['chunk_bytes'])||count($s['hashes'])!==$s['received_chunks']
            ||$s['received_bytes']!==min($asset['size'],$s['received_chunks']*$asset['chunk_bytes'])||!is_bool($s['complete']??null)||$s['complete']!==($s['received_bytes']===$asset['size']))throw new RuntimeException('Saved upload progress is unavailable.',409);
        foreach($s['hashes'] as $hash)if(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))throw new RuntimeException('Saved chunk evidence is unavailable.',409);
        if($s['complete']&&(!is_string($s['sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$s['sha256'])||!is_string($s['extension']??null)
            ||!hash_equals($asset['fingerprint'],music_intake_fingerprint_v1($asset['size'],$asset['chunk_bytes'],$s['hashes']))))throw new RuntimeException('Saved complete-file evidence is unavailable.',409);
    }
    return $state;
}

function music_intake_copied_path_v1(array $row,string $key,array $state): string
{
    if(!in_array($key,['master','artwork'],true)||!preg_match('/\A[a-f0-9]{64}\z/D',(string)($state['sha256']??''))||!in_array($state['extension']??null,['mp3','m4a','wav','ogg','jpg','png','webp'],true))throw new RuntimeException('Verified file evidence is incomplete.',409);
    $name='intake-'.$row['session_id'].'-'.substr($state['sha256'],0,24).'.'.$state['extension'];
    return $key==='master'?'/uploads/artist-music/'.(int)$row['workspace_id'].'/'.$name:'/uploads/artist-media/'.(int)$row['workspace_id'].'/photos/'.$name;
}

function music_intake_copy_referenced_v1(PDO $pdo,int $wid,string $path,string $key): bool
{
    try{
        if($key==='master')return artist_music_v185_audio_is_referenced($wid,$path);
        $q=$pdo->prepare('SELECT 1 FROM artist_catalog_photos_v181 WHERE workspace_id=? AND image_path=? LIMIT 1');$q->execute([$wid,$path]);return (bool)$q->fetchColumn();
    }catch(Throwable){return true;}
}

/** Keep the lock file and DB tombstone; unlink only this session's known copies. */
function music_intake_clean_locked_v1(PDO $pdo,array $scope,array $row,mixed $lock): void
{
    music_intake_assert_lock_v1($lock,$row);if($row['cleaned_at']!==null)return;
    if(!in_array($row['status'],['cancelled','expired','committed'],true))return;
    $state=music_intake_state_v1($row);$directory=music_intake_directory_v1($row,false);
    foreach($state as $key=>$asset){
        if(!in_array($key,['master','artwork'],true))throw new RuntimeException('The staging role is unavailable.',409);
        $stage=$directory.'/'.$key.'.part';if(is_link($stage))throw new RuntimeException('Staging cleanup requires the original local file.',409);
        if(is_file($stage)&&!unlink($stage))throw new RuntimeException('The staged file could not be discarded yet.',503);
        if(!empty($asset['sha256'])){
            $relative=music_intake_copied_path_v1($row,$key,$asset);$copy=STONEFELLOW_ROOT.$relative;
            if($row['status']!=='committed'&&!music_intake_copy_referenced_v1($pdo,(int)$row['workspace_id'],$relative,$key)&&is_file($copy)&&!is_link($copy)&&!unlink($copy))throw new RuntimeException('An unused copied asset could not be discarded yet.',503);
            if(is_file($copy.'.part')&&!is_link($copy.'.part')&&!unlink($copy.'.part'))throw new RuntimeException('An interrupted copied asset could not be discarded yet.',503);
        }
    }
    $pdo->prepare('UPDATE music_intake_sessions_v1 SET cleaned_at=? WHERE session_id=? AND workspace_id=? AND user_id=? AND status IN (\'committed\',\'cancelled\',\'expired\')')
        ->execute([gmdate('Y-m-d H:i:s'),$row['session_id'],$scope['workspace']['id'],$scope['owner_user_id']]);
}

function music_intake_expire_locked_v1(PDO $pdo,array $scope,array $row,mixed $lock): array
{
    music_intake_assert_lock_v1($lock,$row);
    if($row['receipt_json']!==null&&$row['status']!=='committed')throw new RuntimeException('Saved completion evidence is inconsistent.',409);
    if($row['receipt_json']===null&&(int)$row['expires_at']<=time()&&!in_array($row['status'],['cancelled','expired'],true)){
        $pdo->prepare("UPDATE music_intake_sessions_v1 SET status='expired',updated_at=? WHERE session_id=? AND workspace_id=? AND user_id=? AND receipt_json IS NULL")
            ->execute([gmdate('Y-m-d H:i:s'),$row['session_id'],$scope['workspace']['id'],$scope['owner_user_id']]);$row['status']='expired';
    }
    if(in_array($row['status'],['cancelled','expired','committed'],true))music_intake_clean_locked_v1($pdo,$scope,$row,$lock);
    return music_intake_row_v1($pdo,$scope,$row['session_id']);
}

/** Bounded cleanup never steals a live session lock or removes its identity. */
function music_intake_cleanup_v1(PDO $pdo,array $user,int $workspaceId,int $limit=10): int
{
    $scope=music_intake_scope_v1($pdo,$user,$workspaceId);$limit=max(1,min(25,$limit));
    $q=$pdo->prepare("SELECT session_id FROM music_intake_sessions_v1 WHERE workspace_id=? AND user_id=? AND cleaned_at IS NULL AND (expires_at<=? OR status IN ('committed','cancelled','expired')) ORDER BY sequence LIMIT ".$limit);$q->execute([$workspaceId,$scope['owner_user_id'],time()]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$cleaned=0;
    foreach($ids as $id){$row=music_intake_row_v1($pdo,$scope,$id);try{$lock=music_intake_lock_v1($row);}catch(RuntimeException $error){if($error->getCode()===423)continue;throw $error;}
        try{music_intake_scope_v1($pdo,$user,$workspaceId);$row=music_intake_row_v1($pdo,$scope,$id);$row=music_intake_expire_locked_v1($pdo,$scope,$row,$lock);if($row['cleaned_at']!==null)++$cleaned;}
        finally{flock($lock,LOCK_UN);fclose($lock);}}
    return $cleaned;
}

function music_intake_receipt_view_v1(PDO $pdo,array $scope,array $receipt): array
{
    $wid=$scope['workspace']['id'];$id=(int)($receipt['catalog_track_id']??0);$catalog=artist_music_v185_track($pdo,$wid,$id);$recording=$catalog?music_song_metadata_v1_row($pdo,$wid,$id):null;
    $matches=$recording&&$recording['recording_id']===($receipt['recording_id']??null);$archived=$matches&&$recording['archived_at']!==null;
    $q=$pdo->prepare('SELECT * FROM tracks WHERE id=? AND workspace_id=?');$q->execute([(int)($receipt['production_track_id']??0),$wid]);$track=$q->fetch(PDO::FETCH_ASSOC);
    $production=$catalog&&$track&&(int)$catalog['source_track_id']===(int)$receipt['production_track_id']&&$matches&&(int)$recording['source_track_id']===(int)$receipt['production_track_id'];
    $canProduce=$production&&!$archived&&music_workspace_resources_v330_can_manage_track($pdo,$track,$scope['user']);
    $available=$catalog&&$matches;
    $receipt['availability']=['catalog'=>(bool)$catalog,'recording'=>(bool)$matches,'production'=>(bool)$production,'archived'=>(bool)$archived,
        'master'=>$available&&($path=artist_music_v185_resolve_audio($pdo,$catalog))!==null&&is_readable($path)&&filesize($path)>0,'project_import'=>(bool)$canProduce];
    $link=static fn(string $path):string=>function_exists('url')?url($path):$path;
    $receipt['editor_url']=$available?$link('/music-library.php?'.http_build_query(['workspace'=>$wid,'tab'=>'tracks','edit'=>$id]+($archived?['archived'=>1]:[])).'#editor'):null;
    $receipt['studio_url']=$canProduce?$link('/music-studio.php?workspace='.$wid.'&track='.$id):null;
    $receipt['project_import_url']=$canProduce?$link('/music-project-import.php?workspace='.$wid.'&track='.$id):null;
    return $receipt;
}

function music_intake_projection_v1(PDO $pdo,array $scope,array $row): array
{
    $manifest=music_intake_decode_v1($row['manifest_json']);$state=music_intake_state_v1($row);$assets=[];$complete=true;$restart=$row['fault']!==null;$limits=music_intake_limits_v1();$limitChanged=false;$missing=false;
    foreach($manifest['assets'] as $descriptor){$s=$state[$descriptor['key']];$done=!empty($s['complete']);$complete=$complete&&$done;
        $limitChanged=$limitChanged||$descriptor['chunk_bytes']>$limits['chunk_bytes']||$descriptor['size']>$limits[$descriptor['key'].'_max_bytes'];
        if(in_array($row['status'],['uploading','paused','ready'],true)&&$s['received_bytes']>0){$path=music_intake_directory_v1($row,false).'/'.$descriptor['key'].'.part';clearstatcache(true,$path);if(is_link($path)||!is_file($path)||filesize($path)<$s['received_bytes'])$missing=true;}
        $assets[]=$descriptor+['received_bytes'=>$s['received_bytes'],'received_chunks'=>$s['received_chunks'],'total_chunks'=>intdiv($descriptor['size']+$descriptor['chunk_bytes']-1,$descriptor['chunk_bytes']),'complete'=>$done];}
    $status=$row['status'];if($row['receipt_json']===null&&!in_array($status,['cancelled','expired'],true)&&(int)$row['expires_at']<=time())$status='expired';
    $albumUnavailable=$manifest['album_id']>0&&!artist_music_v185_album($pdo,$scope['workspace']['id'],$manifest['album_id']);
    if($missing){$restart=true;if(in_array($status,['uploading','paused','ready'],true))$status='paused';}
    $message=$restart?'Acknowledged upload data is unavailable. Cancel this item and start again with the original files.':null;
    if(in_array($status,['uploading','paused','ready'],true)&&($limitChanged||$albumUnavailable)){
        $restart=true;$status='paused';$message=$albumUnavailable?'The original album is no longer available. Cancel this item and choose its album in a new item.':'The hosting upload limit decreased. Cancel this item and fingerprint a new item using the current limit.';
    }
    $receipt=$row['receipt_json']===null?null:music_intake_receipt_view_v1($pdo,$scope,music_intake_decode_v1($row['receipt_json']));
    return ['sequence'=>(int)$row['sequence'],'session_id'=>$row['session_id'],'batch_id'=>$row['batch_id'],'item_id'=>$row['item_id'],
        'title'=>$manifest['title'],'album_id'=>$manifest['album_id'],'duration_seconds'=>$manifest['duration_seconds'],'status'=>$status,
        'created_at'=>gmdate('c',(int)strtotime($row['created_at'].' UTC')),'expires_at'=>gmdate('c',(int)$row['expires_at']),'assets'=>$assets,'project'=>$manifest['project'],
        'can_commit'=>$status==='ready'&&$complete&&!$restart,'receipt'=>$receipt,'restart_required'=>$restart,'message'=>$message];
}

/** Truncate only bytes never acknowledged in durable DB state. */
function music_intake_reconcile_v1(PDO $pdo,array $scope,array $row,mixed $lock): array
{
    music_intake_assert_lock_v1($lock,$row);if(!in_array($row['status'],['uploading','paused','ready'],true))return $row;
    $state=music_intake_state_v1($row);$directory=music_intake_directory_v1($row,false);$lost=false;
    foreach($state as $key=>$asset){$path=$directory.'/'.$key.'.part';if(is_link($path)){ $lost=true;continue; }
        clearstatcache(true,$path);$size=is_file($path)?filesize($path):0;$offset=$asset['received_bytes'];
        if($size===false||$size<$offset){$lost=true;continue;}
        if($size>$offset){$file=fopen($path,'r+b');if(!$file)throw new RuntimeException('Saved upload progress cannot currently be recovered.',503);
            try{if(!ftruncate($file,$offset)||!fflush($file)||(function_exists('fsync')&&!fsync($file)))throw new RuntimeException('Interrupted upload bytes could not be discarded.',503);}finally{fclose($file);}}
    }
    if($lost){$pdo->prepare("UPDATE music_intake_sessions_v1 SET status='paused',fault='staging_missing',updated_at=? WHERE session_id=? AND workspace_id=? AND user_id=? AND receipt_json IS NULL")
        ->execute([gmdate('Y-m-d H:i:s'),$row['session_id'],$scope['workspace']['id'],$scope['owner_user_id']]);$row['status']='paused';$row['fault']='staging_missing';}
    return $row;
}

/** Internal stream receiver. Public requests establish is_uploaded_file before calling it. */
function music_intake_receive_v1(PDO $pdo,array $scope,array $row,mixed $lock,string $key,int $index,mixed $incoming): array
{
    music_intake_assert_lock_v1($lock,$row);
    if(!in_array($key,['master','artwork'],true)||$index<0||!is_resource($incoming)||get_resource_type($incoming)!=='stream')throw new RuntimeException('Choose the original file and chunk.',422);
    return music_intake_transaction_v1($pdo,$scope['workspace']['id'],$scope['user'],function()use($pdo,$scope,$row,$lock,$key,$index,$incoming):array{
        $scope=music_intake_scope_v1($pdo,$scope['user'],$scope['workspace']['id'],true);$row=music_intake_row_v1($pdo,$scope,$row['session_id'],true);$row=music_intake_reconcile_v1($pdo,$scope,$row,$lock);
        if((int)$row['expires_at']<=time()||in_array($row['status'],['cancelled','expired','committed'],true))throw new RuntimeException('This upload no longer accepts file bytes. Read its saved result.',410);
        if($row['fault']!==null)throw new RuntimeException('Saved upload bytes are unavailable. Cancel this item and start again.',409);
        $manifest=music_intake_decode_v1($row['manifest_json']);$descriptors=array_column($manifest['assets'],null,'key');$descriptor=$descriptors[$key]??null;
        if(!$descriptor)throw new RuntimeException('This file role was not associated with the original song.',422);
        $limits=music_intake_limits_v1();if($descriptor['chunk_bytes']>$limits['chunk_bytes']||$descriptor['size']>$limits[$key.'_max_bytes'])throw new RuntimeException('The hosting upload limit decreased. Cancel this item, probe again and fingerprint a new intake item.',409);
        $total=intdiv($descriptor['size']+$descriptor['chunk_bytes']-1,$descriptor['chunk_bytes']);if($index>=$total)throw new RuntimeException('The chunk index exceeds this file.',422);
        $required=min($descriptor['chunk_bytes'],$descriptor['size']-$index*$descriptor['chunk_bytes']);$stat=fstat($incoming);
        if(!$stat||$stat['size']!==$required||fseek($incoming,0)!==0)throw new RuntimeException('The received chunk size does not match its immutable file position.',422);
        $hashContext=hash_init('sha256');$read=hash_update_stream($hashContext,$incoming);$digest=hash_final($hashContext);
        if($read!==$required||fseek($incoming,0)!==0)throw new RuntimeException('The received file chunk is incomplete.',422);
        $state=music_intake_state_v1($row);$asset=$state[$key];$path=music_intake_directory_v1($row,false).'/'.$key.'.part';
        if($index<$asset['received_chunks']){
            if(!hash_equals($asset['hashes'][$index],$digest))throw new RuntimeException('This chunk was already acknowledged with different file content.',409);
            $current=fopen($path,'rb');if(!$current)throw new RuntimeException('Acknowledged upload bytes are unavailable.',409);
            try{if(fseek($current,$index*$descriptor['chunk_bytes'])!==0)throw new RuntimeException('Acknowledged upload bytes are unavailable.',409);$check=hash_init('sha256');$bytes=hash_update_stream($check,$current,$required);$actual=hash_final($check);}
            finally{fclose($current);}
            if($bytes!==$required||!hash_equals($digest,$actual))throw new RuntimeException('Acknowledged upload bytes changed. Cancel this item and start again.',409);
            return ['row'=>$row,'replayed'=>true];
        }
        if($row['status']==='paused')throw new RuntimeException('This song is paused. Resume it explicitly before sending more bytes.',409);
        if($index!==$asset['received_chunks'])throw new RuntimeException('Read the durable upload offset before sending the next chunk.',409);
        if(is_link($path))throw new RuntimeException('The original upload file is unavailable.',409);
        $target=fopen($path,'c+b');if(!$target)throw new RuntimeException('The upload chunk could not be stored.',503);@chmod($path,0600);
        try{
            if(!ftruncate($target,$asset['received_bytes'])||fseek($target,$asset['received_bytes'])!==0||stream_copy_to_stream($incoming,$target,$required)!==$required||!fflush($target)||(function_exists('fsync')&&!fsync($target)))throw new RuntimeException('The upload chunk was not durably saved. Read its confirmed offset and retry.',503);
        }finally{fclose($target);}
        ++$asset['received_chunks'];$asset['received_bytes']+=$required;$asset['hashes'][]=$digest;
        if($asset['received_bytes']===$descriptor['size']){
            if(!hash_equals($descriptor['fingerprint'],music_intake_fingerprint_v1($descriptor['size'],$descriptor['chunk_bytes'],$asset['hashes'])))throw new RuntimeException('The uploaded file content does not match its original fingerprint. Reselect the original file before retrying.',409);
            if(artist_music_v185_protected_file($path))throw new RuntimeException('Choose original audio and artwork. Protected files belong in the player.',422);
            $validation=$key==='master'?artist_music_v185_validate_audio_file($path,$descriptor['name']):artist_media_v182_validate_photo_file($path);
            $asset['sha256']=hash_file('sha256',$path);$asset['extension']=$validation['extension'];$asset['complete']=true;
        }
        $state[$key]=$asset;$complete=!array_filter($state,static fn(array $value):bool=>empty($value['complete']));$status=$complete?'ready':'uploading';
        if((int)$row['expires_at']<=time())throw new RuntimeException('The absolute upload lease expired before this chunk was acknowledged.',410);
        music_intake_scope_v1($pdo,$scope['user'],$scope['workspace']['id'],true);
        $pdo->prepare('UPDATE music_intake_sessions_v1 SET assets_json=?,status=?,updated_at=? WHERE session_id=? AND workspace_id=? AND user_id=?')->execute([music_intake_encode_v1($state),$status,gmdate('Y-m-d H:i:s'),$row['session_id'],$scope['workspace']['id'],$scope['owner_user_id']]);
        return ['row'=>music_intake_row_v1($pdo,$scope,$row['session_id']),'replayed'=>false];
    });
}

/**
 * Unforgeable by a public JSON/multipart request. The private constructor binds
 * one live PDO, owner, workspace, locked session, canonical input and file hashes.
 */
final class MusicIntakeVerifiedAssetsV1
{
    private array $copies=[];
    private function __construct(private PDO $pdo,private array $scope,private array $row,private mixed $lock,private array $state,private array $input,private string $hash){}

    public static function fromSession(PDO $pdo,array $user,int $workspaceId,string $sessionId,mixed $lock): self
    {
        $scope=music_intake_scope_v1($pdo,$user,$workspaceId);$row=music_intake_row_v1($pdo,$scope,music_intake_session_id_v1($sessionId));music_intake_assert_lock_v1($lock,$row);
        if($row['status']!=='ready'||$row['fault']!==null||$row['receipt_json']!==null||(int)$row['expires_at']<=time())throw new RuntimeException('Finish and review the original files before committing this song.',409);
        $manifest=music_intake_decode_v1($row['manifest_json']);$state=music_intake_state_v1($row);$limits=music_intake_limits_v1();$digests=[];
        artist_music_v185_validate_album($pdo,$workspaceId,$manifest['album_id']);
        foreach($manifest['assets'] as $descriptor){$key=$descriptor['key'];$asset=$state[$key];$path=music_intake_directory_v1($row,false).'/'.$key.'.part';
            if(empty($asset['complete'])||$asset['received_bytes']!==$descriptor['size']||$descriptor['size']>$limits[$key.'_max_bytes']||$descriptor['chunk_bytes']>$limits['chunk_bytes'])throw new RuntimeException('A file is incomplete or the hosting limit changed. Review its upload before committing.',409);
            if(!hash_equals($descriptor['fingerprint'],music_intake_fingerprint_v1($descriptor['size'],$descriptor['chunk_bytes'],$asset['hashes'])))throw new RuntimeException('The file fingerprint evidence changed.',409);
            if(is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)!==$descriptor['size']||!is_string($asset['sha256']??null)||!hash_equals($asset['sha256'],hash_file('sha256',$path)))throw new RuntimeException('The verified staged file is unavailable or changed. Cancel this item and start again.',409);
            if(artist_music_v185_protected_file($path))throw new RuntimeException('Choose original audio and artwork. Protected files belong in the player.',422);
            $validation=$key==='master'?artist_music_v185_validate_audio_file($path,$descriptor['name']):artist_media_v182_validate_photo_file($path);
            if($validation['extension']!==$asset['extension'])throw new RuntimeException('The verified file type changed.',409);
            $digests[$key==='master'?'audio_file':'cover_file']=$asset['sha256'];
        }
        $input=['title'=>$manifest['title'],'album_id'=>$manifest['album_id'],'duration_seconds'=>$manifest['duration_seconds'],
            'visibility'=>'members','is_published'=>0,'metadata_revision'=>0,'request_key'=>'intake_'.$sessionId,
            'music_metadata'=>music_song_metadata_v1_defaults(['title'=>$manifest['title']])];
        return new self($pdo,$scope,$row,$lock,$state,$input,music_catalog_request_hash_values_v1('track','save',$input,$digests));
    }

    public function input(): array{return $this->input;}
    public function payloadHash(): string{return $this->hash;}

    public function assertContext(PDO $pdo,int $workspaceId,array $user,string $kind,string $action,array $input,array $files): void
    {
        music_intake_assert_lock_v1($this->lock,$this->row);
        if($pdo!==$this->pdo||$workspaceId!==$this->scope['workspace']['id']||(int)($user['id']??0)!==$this->scope['owner_user_id']||$kind!=='track'||$action!=='save'||$files!==[]
            ||music_intake_encode_v1($input)!==music_intake_encode_v1($this->input))throw new RuntimeException('Verified intake assets belong to another exact song request.',409);
    }

    public function currentUser(PDO $pdo,int $workspaceId,array $user): array
    {
        $this->assertContext($pdo,$workspaceId,$user,'track','save',$this->input,[]);
        $scope=music_intake_scope_v1($pdo,$user,$workspaceId,true);$row=music_intake_row_v1($pdo,$scope,$this->row['session_id'],true);
        if(!hash_equals($row['manifest_hash'],$this->row['manifest_hash'])||$row['assets_json']!==$this->row['assets_json']||$row['status']!=='ready'||$row['fault']!==null||(int)$row['expires_at']<=time())throw new RuntimeException('The original intake review changed before its canonical save.',409);
        return $scope['user'];
    }

    public function transaction(PDO $pdo,int $workspaceId,callable $write): mixed
    {
        music_intake_assert_lock_v1($this->lock,$this->row);
        if($pdo!==$this->pdo||$workspaceId!==$this->scope['workspace']['id'])throw new RuntimeException('Use the original intake workspace transaction.',409);
        return music_intake_transaction_v1($pdo,$workspaceId,$this->scope['user'],$write);
    }

    public function store(string $key): string
    {
        music_intake_assert_lock_v1($this->lock,$this->row);if(!isset($this->state[$key]))return '';
        $asset=$this->state[$key];$relative=music_intake_copied_path_v1($this->row,$key,$asset);$destination=STONEFELLOW_ROOT.$relative;$directory=dirname($destination);
        $parts=explode('/',trim(substr($directory,strlen(rtrim(STONEFELLOW_ROOT,'/'))),'/'));$walk=rtrim(STONEFELLOW_ROOT,'/');
        foreach($parts as $part){$walk.='/'.$part;if(is_link($walk))throw new RuntimeException('Final music storage requires a local directory.',503);if(!is_dir($walk)&&!mkdir($walk,0750)&&!is_dir($walk))throw new RuntimeException('Final music storage is unavailable.',503);}
        $protected=STONEFELLOW_ROOT.($key==='master'?'/uploads/artist-music':'/uploads/artist-media');if(!is_file($protected.'/.htaccess'))file_put_contents($protected.'/.htaccess',"Require all denied\nDeny from all\n");
        if(is_link($destination)||is_link($destination.'.part'))throw new RuntimeException('The original copied music file is unavailable.',409);
        if(is_file($destination)){
            if(!hash_equals($asset['sha256'],hash_file('sha256',$destination)))throw new RuntimeException('An interrupted copied music file changed. Cancel this intake item before restarting.',409);
            $this->copies[$key]=$relative;return $relative;
        }
        $source=music_intake_directory_v1($this->row,false).'/'.$key.'.part';$input=fopen($source,'rb');$output=fopen($destination.'.part','w+b');
        if(!$input||!$output){if(is_resource($input))fclose($input);if(is_resource($output))fclose($output);throw new RuntimeException('The verified music file could not be copied yet.',503);}
        try{$copied=stream_copy_to_stream($input,$output);if($copied!==$asset['received_bytes']||!fflush($output)||(function_exists('fsync')&&!fsync($output)))throw new RuntimeException('The copied music file is incomplete.',503);}
        finally{fclose($input);fclose($output);}
        if(!hash_equals($asset['sha256'],hash_file('sha256',$destination.'.part'))){@unlink($destination.'.part');throw new RuntimeException('The copied music file failed content verification.',409);}
        if(!rename($destination.'.part',$destination))throw new RuntimeException('The verified music file could not be finalized.',503);
        @chmod($destination,0640);$this->copies[$key]=$relative;return $relative;
    }

    public function deleteUnreferencedCopy(string $key): void
    {
        if(!isset($this->state[$key]))return;$relative=music_intake_copied_path_v1($this->row,$key,$this->state[$key]);$path=STONEFELLOW_ROOT.$relative;
        if(!music_intake_copy_referenced_v1($this->pdo,$this->scope['workspace']['id'],$relative,$key)&&is_file($path)&&!is_link($path))@unlink($path);
    }

    /** Called only inside the canonical save, beside its original request receipt. */
    public function recordReceipt(PDO $pdo,int $workspaceId,array $user,int $catalogId): void
    {
        if(!$pdo->inTransaction())throw new RuntimeException('The intake receipt requires its canonical save transaction.',409);
        $this->assertContext($pdo,$workspaceId,$user,'track','save',$this->input,[]);$scope=music_intake_scope_v1($pdo,$user,$workspaceId,true);$row=music_intake_row_v1($pdo,$scope,$this->row['session_id'],true);
        if($row['receipt_json']!==null){$prior=music_intake_decode_v1($row['receipt_json']);if((int)($prior['catalog_track_id']??0)!==$catalogId)throw new RuntimeException('The original intake receipt changed.',409);return;}
        if($row['status']!=='ready'||!hash_equals($row['manifest_hash'],$this->row['manifest_hash'])||$row['assets_json']!==$this->row['assets_json'])throw new RuntimeException('The reviewed intake target changed.',409);
        if((int)$row['expires_at']<=time())throw new RuntimeException('The absolute intake lease expired before its canonical save completed.',410);
        $catalog=artist_music_v185_track($pdo,$workspaceId,$catalogId);$recording=$catalog?music_song_metadata_v1_row($pdo,$workspaceId,$catalogId,true):null;
        if(!$catalog||!$recording||(int)$catalog['source_track_id']<1||(int)$catalog['is_published']!==0||$catalog['audio_path']!==($this->copies['master']??null))throw new RuntimeException('The canonical intake song did not retain its exact verified master.',409);
        $q=$pdo->prepare('SELECT payload_hash,catalog_track_id FROM music_catalog_requests_v1 WHERE workspace_id=? AND user_id=? AND request_key=?');$q->execute([$workspaceId,$scope['owner_user_id'],$this->input['request_key']]);$canonical=$q->fetch(PDO::FETCH_ASSOC);
        if(!$canonical||!hash_equals($canonical['payload_hash'],$this->hash)||(int)$canonical['catalog_track_id']!==$catalogId)throw new RuntimeException('The canonical request receipt is unavailable.',409);
        $folderKey=$scope['user']['music_folder_key']??null;
        if($folderKey instanceof MusicFolderKeyV1)$folderKey->record($pdo,$row['item_id'],$this->state['master']['sha256'],$catalogId);
        $receipt=['catalog_track_id'=>$catalogId,'recording_id'=>$recording['recording_id'],'work_id'=>$recording['work_id'],'production_track_id'=>(int)$catalog['source_track_id'],
            'asset_id'=>$recording['current_asset_id'],'cover_photo_id'=>(int)($catalog['cover_photo_id']??0)?:null,'created_at'=>gmdate('c')];
        $q=$pdo->prepare("UPDATE music_intake_sessions_v1 SET status='committed',receipt_json=?,updated_at=? WHERE session_id=? AND workspace_id=? AND user_id=? AND receipt_json IS NULL");
        $q->execute([music_intake_encode_v1($receipt),gmdate('Y-m-d H:i:s'),$row['session_id'],$workspaceId,$scope['owner_user_id']]);if($q->rowCount()!==1)throw new RuntimeException('The intake completion changed. Read its saved receipt.',409);
    }
}

function music_intake_start_v1(PDO $pdo,array $scope,array $input): array
{
    $limits=music_intake_limits_v1();$first=is_array($input['assets']??null)?($input['assets'][0]??null):null;$requestChunk=is_array($first)?($first['chunk_bytes']??null):null;
    if(!is_int($requestChunk)||$requestChunk<65536||$requestChunk>8*1024*1024)throw new RuntimeException('Choose the immutable server chunk size.',422);
    // A previously accepted UUID can still recover after host limits decrease.
    // New sessions separately validate against today's limits inside the lock.
    $manifest=music_intake_manifest_v1($input,array_replace($limits,['chunk_bytes'=>$requestChunk,'master_max_bytes'=>1024*1024*1024,'artwork_max_bytes'=>32*1024*1024,'project_max_bytes'=>8*1024*1024*1024]));
    $json=music_intake_encode_v1($manifest);$hash=hash('sha256',$json);$wid=$scope['workspace']['id'];
    music_intake_cleanup_v1($pdo,$scope['user'],$wid);
    return music_intake_transaction_v1($pdo,$wid,$scope['user'],function()use($pdo,$scope,$manifest,$json,$hash,$limits,$wid):array{
        $scope=music_intake_scope_v1($pdo,$scope['user'],$wid,true);
        $q=$pdo->prepare('SELECT session_id,manifest_hash FROM music_intake_sessions_v1 WHERE workspace_id=? AND user_id=? AND item_id=?');$q->execute([$wid,$scope['owner_user_id'],$manifest['item_id']]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){if(!hash_equals($prior['manifest_hash'],$hash))throw new RuntimeException('This item identifier already belongs to different song or file content. Keep the original item or start a new one.',409);return ['row'=>music_intake_row_v1($pdo,$scope,$prior['session_id']),'replayed'=>true];}
        music_intake_manifest_v1($manifest,$limits);
        artist_music_v185_validate_album($pdo,$wid,$manifest['album_id']);
        $q=$pdo->prepare('SELECT COUNT(*) FROM music_intake_sessions_v1 WHERE workspace_id=? AND user_id=? AND batch_id=?');$q->execute([$wid,$scope['owner_user_id'],$manifest['batch_id']]);if((int)$q->fetchColumn()>=$limits['max_batch_items'])throw new RuntimeException('This batch already contains thirty song items. Start a new batch for more songs.',429);
        $q=$pdo->prepare('SELECT COUNT(*) AS sessions,COALESCE(SUM(reserved_bytes),0) AS bytes FROM music_intake_sessions_v1 WHERE workspace_id=? AND user_id=? AND cleaned_at IS NULL');$q->execute([$wid,$scope['owner_user_id']]);$quota=$q->fetch(PDO::FETCH_ASSOC);$bytes=array_sum(array_column($manifest['assets'],'size'));
        if((int)$quota['sessions']>=$limits['max_active_sessions']||(int)$quota['bytes']+$bytes>$limits['max_active_bytes'])throw new RuntimeException('Saved uploads reached the staging quota. Complete or cancel earlier items before adding more.',429);
        $state=[];foreach($manifest['assets'] as $asset)$state[$asset['key']]=['received_chunks'=>0,'received_bytes'=>0,'hashes'=>[],'complete'=>false,'sha256'=>null,'extension'=>null];
        $id=bin2hex(random_bytes(16));$at=gmdate('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO music_intake_sessions_v1(session_id,workspace_id,user_id,batch_id,item_id,manifest_hash,manifest_json,status,assets_json,reserved_bytes,created_at,updated_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id,$wid,$scope['owner_user_id'],$manifest['batch_id'],$manifest['item_id'],$hash,$json,'uploading',music_intake_encode_v1($state),$bytes,$at,$at,time()+$limits['lease_seconds']]);
        return ['row'=>music_intake_row_v1($pdo,$scope,$id),'replayed'=>false];
    });
}

/** JSON/multipart public boundary. No request accepts a trusted path or flag. */
function music_intake_action_v1(PDO $pdo,array $user,int $workspaceId,string $action,array $input,array $files=[]): array
{
    if($pdo->inTransaction())throw new RuntimeException('Use intake outside another uncommitted transaction.',409);
    if(!in_array($action,['probe','start','read','list','pause','resume','cancel','chunk','commit'],true))throw new RuntimeException('Choose a supported song intake action.',422);
    if($action!=='chunk'&&$files!==[])throw new RuntimeException('Upload file bytes only through the chunk action.',422);
    $scope=music_intake_scope_v1($pdo,$user,$workspaceId);$replayed=false;
    if($action==='probe'){
        music_intake_fields_v1($input,[]);$limits=music_intake_limits_v1();if($limits['chunk_bytes']<65536)throw new RuntimeException('PHP upload limits are too small for resumable music uploads.',503);
        return music_intake_response_v1($scope,['limits'=>$limits,'formats'=>['master'=>['mp3','m4a','wav','ogg'],'artwork'=>['jpg','jpeg','png','webp'],'project'=>['zip']]]);
    }
    if($action==='list'){
        music_intake_fields_v1($input,['batch_id','after']);$after=$input['after']??0;if(!is_int($after)||$after<0||$after>PHP_INT_MAX-1)throw new RuntimeException('Use the returned intake sequence cursor.',422);
        $batch=array_key_exists('batch_id',$input)?music_intake_uuid_v1($input['batch_id'],'batch'):null;
        music_intake_cleanup_v1($pdo,$user,$workspaceId);
        $q=$pdo->prepare('SELECT session_id FROM music_intake_sessions_v1 WHERE workspace_id=? AND user_id=? AND sequence>?'.($batch!==null?' AND batch_id=?':'').' ORDER BY sequence LIMIT 26');$q->execute($batch!==null?[$workspaceId,$scope['owner_user_id'],$after,$batch]:[$workspaceId,$scope['owner_user_id'],$after]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$more=count($ids)>25;$ids=array_slice($ids,0,25);$items=[];
        foreach($ids as $id)$items[]=music_intake_projection_v1($pdo,$scope,music_intake_row_v1($pdo,$scope,$id));
        $scope=music_intake_scope_v1($pdo,$user,$workspaceId);return music_intake_response_v1($scope,['items'=>$items,'pagination'=>['next_after'=>$more?$items[count($items)-1]['sequence']:null,'has_more'=>$more,'returned'=>count($items)]]);
    }
    if($action==='start'){$started=music_intake_start_v1($pdo,$scope,$input);$row=$started['row'];$replayed=$started['replayed'];}
    else{
        music_intake_fields_v1($input,$action==='chunk'?['session_id','asset_key','chunk_index']:['session_id']);$row=music_intake_row_v1($pdo,$scope,music_intake_session_id_v1($input['session_id']??null));
    }
    $lock=music_intake_lock_v1($row);
    try{
        $scope=music_intake_scope_v1($pdo,$user,$workspaceId);$row=music_intake_row_v1($pdo,$scope,$row['session_id']);$row=music_intake_expire_locked_v1($pdo,$scope,$row,$lock);
        if(in_array($action,['read','start'],true))$row=music_intake_reconcile_v1($pdo,$scope,$row,$lock);
        elseif($action==='chunk'){
            if(array_keys($files)!==['chunk']||!is_array($files['chunk'])||($files['chunk']['error']??null)!==UPLOAD_ERR_OK||!is_string($files['chunk']['tmp_name']??null)||!is_uploaded_file($files['chunk']['tmp_name']))throw new RuntimeException('Send one actual HTTP-uploaded file chunk.',422);
            if(!is_string($input['asset_key']??null)||!is_int($input['chunk_index']??null))throw new RuntimeException('Choose the exact file role and integer chunk index.',422);
            $chunk=fopen($files['chunk']['tmp_name'],'rb');if(!$chunk)throw new RuntimeException('The received upload chunk is unavailable.',422);
            try{$result=music_intake_receive_v1($pdo,$scope,$row,$lock,$input['asset_key'],$input['chunk_index'],$chunk);$row=$result['row'];$replayed=$result['replayed'];}finally{fclose($chunk);}
        }elseif($action==='commit'){
            if($row['status']==='committed')$replayed=true;
            else{
                if(in_array($row['status'],['cancelled','expired'],true))throw new RuntimeException('This intake item is closed. Its identity cannot create another song.',410);
                $verified=MusicIntakeVerifiedAssetsV1::fromSession($pdo,$user,$workspaceId,$row['session_id'],$lock);
                music_catalog_write($pdo,$workspaceId,$scope['user'],'track','save',$verified->input(),[],$verified);
                $row=music_intake_row_v1($pdo,$scope,$row['session_id']);music_intake_clean_locked_v1($pdo,$scope,$row,$lock);
            }
        }elseif(in_array($action,['pause','resume','cancel'],true)){
            $result=music_intake_transaction_v1($pdo,$workspaceId,$user,function()use($pdo,$user,$workspaceId,$scope,$row,$lock,$action):array{
                $scope=music_intake_scope_v1($pdo,$user,$workspaceId,true);$row=music_intake_row_v1($pdo,$scope,$row['session_id'],true);
                if(in_array($row['status'],['committed','cancelled','expired'],true)){
                    if($action==='resume'&&$row['status']!=='committed')throw new RuntimeException('This intake item is closed. Start a new item to upload files again.',410);
                    return ['row'=>$row,'replayed'=>true];
                }
                $row=music_intake_reconcile_v1($pdo,$scope,$row,$lock);$before=$row['status'];
                if($action==='cancel')$next='cancelled';
                elseif($action==='pause')$next='paused';
                else{if($row['fault']!==null)throw new RuntimeException('Acknowledged upload data is unavailable. Cancel this item and start again.',409);
                    $manifest=music_intake_decode_v1($row['manifest_json']);artist_music_v185_validate_album($pdo,$workspaceId,$manifest['album_id']);$limits=music_intake_limits_v1();
                    foreach($manifest['assets'] as $asset)if($asset['chunk_bytes']>$limits['chunk_bytes']||$asset['size']>$limits[$asset['key'].'_max_bytes'])throw new RuntimeException('The hosting upload limit decreased. Cancel this item and fingerprint a new item using the current limit.',409);
                    $state=music_intake_state_v1($row);$next=array_filter($state,static fn(array $asset):bool=>empty($asset['complete']))?'uploading':'ready';}
                $pdo->prepare('UPDATE music_intake_sessions_v1 SET status=?,updated_at=? WHERE session_id=? AND workspace_id=? AND user_id=?')->execute([$next,gmdate('Y-m-d H:i:s'),$row['session_id'],$workspaceId,$scope['owner_user_id']]);$row['status']=$next;
                return ['row'=>$row,'replayed'=>$before===$next];
            });$row=$result['row'];$replayed=$result['replayed'];if($row['status']==='cancelled')music_intake_clean_locked_v1($pdo,$scope,$row,$lock);
        }
        $scope=music_intake_scope_v1($pdo,$user,$workspaceId);$row=music_intake_row_v1($pdo,$scope,$row['session_id']);$session=music_intake_projection_v1($pdo,$scope,$row);
        music_intake_scope_v1($pdo,$user,$workspaceId);return music_intake_response_v1($scope,['session'=>$session,'replayed'=>$replayed]);
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
