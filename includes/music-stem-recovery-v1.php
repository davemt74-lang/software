<?php
declare(strict_types=1);

/**
 * Durable adapter for the active v79 importer. Its existing parser, reviewed
 * project writer and media validation remain authoritative. The adapter binds
 * every request to one immutable upload and commits state with database effects.
 */
const MUSIC_STEM_RECOVERY_PROTOCOL_V1='vp3_stem_recovery_v1';

function music_stem_recovery_schema_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install stem recovery outside a transaction.',409);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $pk=$sqlite?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $text=$sqlite?'TEXT':'LONGTEXT';$tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_stem_recovery_v1 (
        sequence_id {$pk},id CHAR(32) NOT NULL UNIQUE,owner_user_id INT UNSIGNED NOT NULL,
        workspace_id BIGINT UNSIGNED NOT NULL,track_id BIGINT UNSIGNED NOT NULL,
        manifest_json {$text} NOT NULL,manifest_hash CHAR(64) NOT NULL,state_json {$text} NOT NULL,
        baseline_json {$text} NOT NULL,status VARCHAR(16) NOT NULL,created_at BIGINT NOT NULL,
        expires_at BIGINT NOT NULL,completed_at BIGINT NULL,result_json {$text} NULL,cleaned_at BIGINT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ){$tail}");
    try{$pdo->query('SELECT cleaned_at FROM music_stem_recovery_v1 WHERE 1=0');}
    catch(PDOException){$pdo->exec('ALTER TABLE music_stem_recovery_v1 ADD COLUMN cleaned_at BIGINT NULL');}
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_stem_recovery_operations_v1 (
        session_id CHAR(32) NOT NULL,operation_key VARCHAR(100) NOT NULL,
        request_hash CHAR(64) NOT NULL,response_json {$text} NOT NULL,created_at BIGINT NOT NULL,
        PRIMARY KEY(session_id,operation_key),
        FOREIGN KEY(session_id) REFERENCES music_stem_recovery_v1(id) ON DELETE CASCADE
    ){$tail}");
    foreach(['stem_recovery_list_v1'=>'owner_user_id,workspace_id,track_id,sequence_id',
        'stem_recovery_cleanup_v1'=>'owner_user_id,workspace_id,cleaned_at,expires_at',
        'stem_recovery_quota_v1'=>'owner_user_id,status,expires_at',
        'stem_recovery_reserved_v1'=>'owner_user_id,cleaned_at'] as $name=>$columns){
        if($sqlite)$pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON music_stem_recovery_v1('.$columns.')');
        else{
            $q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');
            $q->execute(['music_stem_recovery_v1',$name]);if(!$q->fetchColumn())$pdo->exec('CREATE INDEX '.$name.' ON music_stem_recovery_v1('.$columns.')');
        }
    }
}

function music_stem_recovery_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT sequence_id,id,owner_user_id,workspace_id,track_id,manifest_json,manifest_hash,state_json,baseline_json,status,created_at,expires_at,completed_at,result_json,cleaned_at FROM music_stem_recovery_v1 WHERE 1=0');
        $pdo->query('SELECT session_id,operation_key,request_hash,response_json,created_at FROM music_stem_recovery_operations_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function music_stem_recovery_json_v1(mixed $value): string
{
    $sort=static function(mixed $v)use(&$sort):mixed{if(!is_array($v))return $v;if(!array_is_list($v))ksort($v,SORT_STRING);return array_map($sort,$v);};
    return json_encode($sort($value),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
}

function music_stem_recovery_decode_v1(string $value): array
{
    if(strlen($value)>2097152)throw new RuntimeException('The saved import exceeds its state limit.',409);
    try{$data=json_decode($value,true,40,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('The saved import state is unavailable.',409);}
    if(!is_array($data))throw new RuntimeException('The saved import state is unavailable.',409);return $data;
}

function music_stem_recovery_lock_v1(PDO $pdo): string
{return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';}

function music_stem_recovery_context_v1(): ?array
{return $GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1']??null;}

function music_stem_recovery_directory_v1(int $owner,string $id): string
{
    if($owner<1||!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new RuntimeException('Invalid saved upload identity.',422);
    return STONEFELLOW_ROOT.'/private/direct-stem-recovery-v1/u'.$owner.'/'.$id;
}

function music_stem_recovery_integer_v1(mixed $value,int $min,int $max): int
{
    if(is_string($value)&&preg_match('/\A(?:0|[1-9][0-9]*)\z/D',$value)&&strlen($value)<16)$value=(int)$value;
    if(!is_int($value)||$value<$min||$value>$max)throw new RuntimeException('Invalid upload count or target.',422);return $value;
}

function music_stem_recovery_descriptor_v1(array $file,array $extensions,int $max,int $safe): array
{
    if(array_diff(array_keys($file),['name','size','fingerprint','chunk_bytes','duration']))throw new RuntimeException('Unsupported file manifest fields.',422);
    $name=$file['name']??null;$fp=$file['fingerprint']??null;
    if(!is_string($name)||$name===''||mb_strlen($name)>255||$name!==stem_clean_filename($name)
        ||!in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),$extensions,true)
        ||!is_string($fp)||!preg_match('/\A[a-f0-9]{64}\z/D',$fp))throw new RuntimeException('Choose a supported file with its exact content fingerprint.',422);
    $size=music_stem_recovery_integer_v1($file['size']??null,1,$max);
    $chunk=music_stem_recovery_integer_v1($file['chunk_bytes']??null,65536,$safe);
    if((int)ceil($size/$chunk)>32768)throw new RuntimeException('This file needs too many upload chunks.',422);
    return ['name'=>$name,'size'=>$size,'fingerprint'=>$fp,'chunk_bytes'=>$chunk];
}

function music_stem_recovery_manifest_v1(array $post): array
{
    $safe=vp3_music_import_safe_chunk_v1(stem_chunk_bytes(),(string)ini_get('upload_max_filesize'),(string)ini_get('post_max_size'));
    if($safe<65536)throw new RuntimeException('The current host upload limit is too small. Pause and contact the administrator.',413);
    foreach(['zip_json','files_json'] as $field)if(!is_string($post[$field]??null)||strlen($post[$field])>131072)throw new RuntimeException('The import manifest is invalid or too large.',422);
    $zip=music_stem_recovery_descriptor_v1(music_stem_recovery_decode_v1($post['zip_json']),['zip'],stem_max_package_bytes(),$safe);
    $raw=music_stem_recovery_decode_v1($post['files_json']);
    if(!array_is_list($raw)||count($raw)>96)throw new RuntimeException('Choose up to 96 stems.',422);
    $files=[];$names=[];$bytes=0;
    foreach($raw as $file){
        if(!is_array($file))throw new RuntimeException('Invalid stem descriptor.',422);
        $clean=music_stem_recovery_descriptor_v1($file,['mp3','wav'],stem_max_package_bytes(),$safe);
        $key=mb_strtolower($clean['name']);if(isset($names[$key]))throw new RuntimeException('Rename duplicate stem filenames before import.',422);
        $names[$key]=true;$files[]=$clean;$bytes+=$clean['size'];
    }
    $expects=music_stem_recovery_integer_v1($post['has_rpp']??0,0,1)===1;
    $requires=music_stem_recovery_integer_v1($post['require_rpp']??0,0,1)===1;
    $rpp=null;
    if($expects){$rpp=music_stem_recovery_descriptor_v1(['name'=>$post['rpp_name']??null,'size'=>$post['rpp_size']??null,
        'fingerprint'=>$post['rpp_fingerprint']??null,'chunk_bytes'=>$post['rpp_chunk_bytes']??null],['rpp','rpp-bak'],64*1024*1024,$safe);$bytes+=$rpp['size'];}
    if(($requires&&!$rpp)||(!$files&&!$rpp)||$bytes>stem_max_package_bytes())throw new RuntimeException('Choose one project within the configured extracted size limit.',422);
    $intake=$post['intake_session_id']??'';
    if(!is_string($intake)||($intake!==''&&!preg_match('/\A[a-f0-9]{32}\z/D',$intake)))throw new RuntimeException('Invalid intake association.',422);
    return ['zip'=>$zip,'files'=>$files,'rpp'=>$rpp,'requires_rpp'=>$requires,'intake_session_id'=>$intake,'total_bytes'=>$bytes];
}

function music_stem_recovery_scope_v1(PDO $pdo,array $user,int $wid,int $trackId,bool $lock=false): array
{
    if((int)($user['id']??0)<1||$wid<1||$trackId<1)throw new RuntimeException('Choose an exact workspace song.',403);
    if(function_exists('db')&&db()!==$pdo)throw new RuntimeException('Use the current account connection.',403);
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Project import requires the signed-in producer.',403);
    $suffix=$lock?music_stem_recovery_lock_v1($pdo):'';
    // Match the canonical workspace writer lock order. Locking reads occur
    // before ordinary permission helpers can establish a MySQL RR snapshot.
    $q=$pdo->prepare('SELECT * FROM artist_workspaces_v181 WHERE id=?'.$suffix);$q->execute([$wid]);$workspace=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1'.$suffix);$q->execute([(int)$user['id']]);$live=$q->fetch(PDO::FETCH_ASSOC);
    if(!$workspace||!$live)throw new RuntimeException('Workspace access changed.',403);
    if($lock){
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.$suffix);$q->execute([(int)$workspace['artist_user_id']]);
        if(!$q->fetchColumn())throw new RuntimeException('Workspace owner access changed.',403);
        $q=$pdo->prepare('SELECT team_role FROM artist_team_members WHERE artist_user_id=? AND member_user_id=?'.$suffix);
        $q->execute([(int)$workspace['artist_user_id'],(int)$user['id']]);$q->fetchAll();
    }
    if(!$live||!has_permission('account.access',$live)||!music_workspace_resources_v330_can_access($pdo,$wid,$live))throw new RuntimeException('Workspace access changed.',403);
    $q=$pdo->prepare('SELECT * FROM tracks WHERE id=? AND workspace_id=?'.($lock?music_stem_recovery_lock_v1($pdo):''));$q->execute([$trackId,$wid]);$track=$q->fetch(PDO::FETCH_ASSOC);
    if(!$track||!can_manage_track_production($track,$live))throw new RuntimeException('This song is unavailable for production changes.',403);
    $q=$pdo->prepare('SELECT * FROM artist_catalog_tracks_v181 WHERE workspace_id=? AND source_track_id=? ORDER BY id'.($lock?music_stem_recovery_lock_v1($pdo):''));$q->execute([$wid,$trackId]);$catalog=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($catalog)!==1)throw new RuntimeException('Review this song’s catalog mapping before importing a project.',409);
    $meta=music_song_metadata_v1_row($pdo,$wid,(int)$catalog[0]['id'],$lock);
    if(!$meta||!empty($meta['archived_at'])||(int)$meta['source_track_id']!==$trackId)throw new RuntimeException('The song is archived or its recording mapping changed.',409);
    $q=$pdo->prepare('SELECT id,workspace_id FROM track_projects WHERE track_id=? ORDER BY id'.$suffix);$q->execute([$trackId]);$projects=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($projects)>1)throw new RuntimeException('Review duplicate production projects before importing.',409);
    foreach($projects as $project)if((int)($project['workspace_id']??0)!==$wid)throw new RuntimeException('Review this project’s workspace mapping before importing.',409);
    $q=$pdo->prepare('SELECT id,workspace_id,project_id FROM track_stems WHERE track_id=? AND is_active=1 ORDER BY id'.$suffix);$q->execute([$trackId]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $stem)if((int)($stem['workspace_id']??0)!==$wid||(int)($stem['project_id']??0)!==(int)($projects[0]['id']??0))throw new RuntimeException('Review the active stems’ project and workspace mapping before importing.',409);
    return ['user'=>$live,'workspace_id'=>$wid,'track'=>$track,'catalog'=>$catalog[0],'metadata'=>$meta,'has_existing_project'=>count($projects)>0];
}

function music_stem_recovery_baseline_v1(PDO $pdo,array $scope): array
{
    $id=(int)$scope['track']['id'];
    $q=$pdo->prepare('SELECT * FROM track_projects WHERE track_id=? ORDER BY id');$q->execute([$id]);$projects=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($projects)>1)throw new RuntimeException('Review duplicate production projects before importing.',409);
    $q=$pdo->prepare('SELECT * FROM track_stems WHERE track_id=? AND is_active=1 ORDER BY id');$q->execute([$id]);$stems=$q->fetchAll(PDO::FETCH_ASSOC);
    $baseline=['track'=>hash('sha256',music_stem_recovery_json_v1($scope['track'])),
        'catalog'=>hash('sha256',music_stem_recovery_json_v1($scope['catalog'])),
        'metadata'=>hash('sha256',music_stem_recovery_json_v1($scope['metadata'])),
        'project'=>hash('sha256',music_stem_recovery_json_v1($projects)),
        'stems'=>hash('sha256',music_stem_recovery_json_v1($stems))];
    // Canonical JSON sorts object keys; strict PHP array equality also compares
    // their order. Keep live and persisted fences in the same canonical order.
    ksort($baseline,SORT_STRING);return $baseline;
}

function music_stem_recovery_row_v1(PDO $pdo,int $owner,int $wid,int $trackId,string $id,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM music_stem_recovery_v1 WHERE id=? AND owner_user_id=? AND workspace_id=? AND track_id=?'.($lock?music_stem_recovery_lock_v1($pdo):''));
    $q->execute([$id,$owner,$wid,$trackId]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Saved progress is evidence of acknowledged chunks, never a guessed offset. */
function music_stem_recovery_state_v1(array $row): array
{
    $state=music_stem_recovery_decode_v1($row['state_json']);$manifest=music_stem_recovery_decode_v1($row['manifest_json']);
    if(!is_array($state['files']??null)||!array_is_list($state['files'])||count($state['files'])!==count($manifest['files']))throw new RuntimeException('Saved project progress is unavailable.',409);
    $check=static function(array $progress,array $file):void{
        $chunks=(int)ceil($file['size']/$file['chunk_bytes']);$next=$progress['next_chunk']??null;$written=$progress['written']??null;$hashes=$progress['chunk_hashes']??null;
        if(!is_int($next)||$next<0||$next>$chunks||!is_int($written)||$written!==min($file['size'],$next*$file['chunk_bytes'])
            ||!is_array($hashes)||!array_is_list($hashes)||count($hashes)!==$next)throw new RuntimeException('Saved chunk progress is inconsistent. Cancel and restart this staging.',409);
        foreach($hashes as $hash)if(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))throw new RuntimeException('Saved chunk evidence is unavailable.',409);
        if($next===$chunks&&!hash_equals($file['fingerprint'],hash('sha256',"vp3-file-v1\n".$file['size']."\n".$file['chunk_bytes']."\n".implode("\n",$hashes))))throw new RuntimeException('Saved complete-file evidence is inconsistent.',409);
    };
    foreach($manifest['files'] as $index=>$file){$progress=$state['files'][$index];$check($progress,$file);
        if(!is_bool($progress['complete']??null)||$progress['complete']!==($progress['written']===$file['size']))throw new RuntimeException('Saved file completion is inconsistent.',409);}
    if($manifest['rpp'])$check(['next_chunk'=>$state['rpp_next_chunk']??null,'written'=>$state['rpp_written']??null,'chunk_hashes'=>$state['rpp_chunk_hashes']??null],$manifest['rpp']);
    return $state;
}

function music_stem_recovery_storage_available_v1(array $row,array $state,array $manifest): bool
{
    if(in_array($row['status'],['complete','cancelled','expired'],true))return true;
    $dir=music_stem_recovery_directory_v1((int)$row['owner_user_id'],$row['id']);
    if(is_link($dir)||!is_dir($dir))return false;
    foreach($manifest['files'] as $index=>$file){$written=$state['files'][$index]['written'];if($written===0)continue;
        $path=$dir.'/stem-'.str_pad((string)$index,3,'0',STR_PAD_LEFT).'.'.strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
        clearstatcache(true,$path);if(is_link($path)||!is_file($path)||filesize($path)<$written)return false;
    }
    if($manifest['rpp']&&($written=$state['rpp_written'])>0){$path=$dir.'/project.rpp.part';
        clearstatcache(true,$path);if(is_link($path)||!is_file($path)||filesize($path)<$written)return false;}
    return true;
}

function music_stem_recovery_projection_v1(PDO $pdo,array $row,?array $scope=null): array
{
    $state=music_stem_recovery_state_v1($row);$manifest=music_stem_recovery_decode_v1($row['manifest_json']);
    $status=$row['status'];$conflict=false;$availability='';
    if(!in_array($status,['complete','cancelled','expired'],true)){
        if((int)$row['expires_at']<time())$status='expired';
        elseif($scope!==null&&music_stem_recovery_baseline_v1($pdo,$scope)!==music_stem_recovery_decode_v1($row['baseline_json'])){$status='stale';$conflict=true;}
        elseif(!music_stem_recovery_storage_available_v1($row,$state,$manifest)){$status='stale';$conflict=true;$availability='Previously acknowledged project files are unavailable. Cancel this staging and select the package again.';}
    }
    $files=[];foreach($manifest['files'] as $index=>$file){$current=$state['files'][$index]??[];
        $files[]=['index'=>$index,'next_chunk'=>(int)($current['next_chunk']??0),'written'=>(int)($current['written']??0),'complete'=>!empty($current['complete'])];}
    $receipt=$row['result_json']===null?null:music_stem_recovery_decode_v1($row['result_json']);
    if($receipt!==null&&$scope!==null){$receipt['available']=music_stem_recovery_baseline_v1($pdo,$scope)===music_stem_recovery_decode_v1($row['baseline_json']);
        if(!$receipt['available'])$receipt['availability']='The song or project has changed since this import.';}
    return ['session_id'=>$row['id'],'status'=>$status,'sequence'=>(int)$row['sequence_id'],'expires_at'=>gmdate('c',(int)$row['expires_at']),
        'owner_user_id'=>(int)$row['owner_user_id'],'workspace_id'=>(int)$row['workspace_id'],'track_id'=>(int)$row['track_id'],
        'manifest'=>$manifest,'files'=>$files,'rpp'=>['next_chunk'=>(int)($state['rpp_next_chunk']??0),'written'=>(int)($state['rpp_written']??0),'complete'=>!empty($state['rpp_path'])||!empty($state['save']['rpp_prepared'])],
        'stage'=>(string)($state['recovery_stage']??'uploading'),'next_index'=>(int)($state['save']['next_index']??0),
        'pending_index'=>isset($state['save']['pending_row']['index'])?(int)$state['save']['pending_row']['index']:null,
        'review'=>!empty($state['review_approved'])?($state['review']??null):($state['review_defaults']??null),
        'review_approved'=>!empty($state['review_approved']),'receipt'=>$receipt,
        'can_resume'=>!in_array($status,['complete','cancelled','expired','stale'],true),'conflict'=>$conflict,'availability'=>$availability];
}

function music_stem_recovery_store_state_v1(array $state): void
{
    $context=music_stem_recovery_context_v1();if(!$context)throw new LogicException('No recovery transaction.');
    $manifest=music_stem_recovery_decode_v1($context['row']['manifest_json']);
    foreach($state['files']??[] as $index=>&$file){$file['fingerprint']=$manifest['files'][$index]['fingerprint'];$file['chunk_bytes']=$manifest['files'][$index]['chunk_bytes'];}unset($file);
    if($manifest['rpp']){$state['rpp_fingerprint']=$manifest['rpp']['fingerprint'];$state['rpp_chunk_bytes']=$manifest['rpp']['chunk_bytes'];}
    $stage=match($context['action']){
        'init'=>'uploading','meta','review_prepare'=>'metadata','review'=>'reviewed','save_open'=>'save_open',
        'save_rpp'=>'save_rpp','save_db'=>'save_db','row_add','file_place'=>'rows','save_finish'=>'complete',
        default=>$state['recovery_stage']??'uploading',
    };
    $state['recovery_stage']=$stage;
    if(in_array($context['action'],['meta','review_prepare'],true))$state['review_approved']=false;
    if($context['action']==='review')$state['review_approved']=true;
    if($context['action']==='save_rpp')$state['save']['rpp_prepared']=true;
    $json=music_stem_recovery_json_v1($state);
    if(strlen($json)>2097152)throw new RuntimeException('This project exceeds the recovery state limit.',422);
    $context['pdo']->prepare('UPDATE music_stem_recovery_v1 SET state_json=? WHERE id=?')->execute([$json,$context['row']['id']]);
    $context['row']['state_json']=$json;
    // A newly created empty project is our own staged effect. All other target
    // facts retain the initialization fence until the final atomic activation.
    if($context['action']==='save_db'){
        $current=music_stem_recovery_baseline_v1($context['pdo'],$context['scope']);
        $before=music_stem_recovery_decode_v1($context['row']['baseline_json']);$before['project']=$current['project'];
        $context['row']['baseline_json']=music_stem_recovery_json_v1($before);
        $context['pdo']->prepare('UPDATE music_stem_recovery_v1 SET baseline_json=? WHERE id=?')->execute([$context['row']['baseline_json'],$context['row']['id']]);
    }
    $GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1']=$context;
}

function music_stem_recovery_defer_v1(Closure $cleanup): void
{
    if(!music_stem_recovery_context_v1()){$cleanup();return;}
    $GLOBALS['VP3_STEM_RECOVERY_CLEANUP_V1'][]=$cleanup;
}

function music_stem_recovery_rollback_v1(): void
{
    $context=music_stem_recovery_context_v1();if($context&&$context['pdo']->inTransaction())$context['pdo']->rollBack();
    unset($GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1'],$GLOBALS['VP3_STEM_RECOVERY_CLEANUP_V1']);
}

/** Only server-generated paths below this session's final folders are copied. */
function music_stem_recovery_copy_v1(string $source,string $target): bool
{
    if(!music_stem_recovery_context_v1())return rename($source,$target);
    if(!is_file($source)||is_link($source))return false;
    // The target already contains the immutable session token. A deterministic
    // temporary path is reclaimable even after SIGKILL before rename/state save.
    $temp=$target.'.recovery.tmp';
    if(is_link($temp))return false;
    try{if(!copy($source,$temp)||filesize($source)!==filesize($temp)||hash_file('sha256',$source)!==hash_file('sha256',$temp))return false;
        if(!rename($temp,$target))return false;return true;}
    finally{if(is_file($temp))unlink($temp);}
}

function music_stem_recovery_request_hash_v1(array $post,array $uploads): string
{
    unset($post['csrf_token'],$post['operation_key']);
    $files=[];
    if(array_diff(array_keys($uploads),['chunk']))throw new RuntimeException('Send only the declared file chunk.',422);
    foreach($uploads as $key=>$file){
        $path=$file['tmp_name']??null;
        if(!is_string($path)||(int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($path))
            throw new RuntimeException('The file chunk did not complete its HTTP upload.',422);
        $files[$key]=['size'=>filesize($path),'sha256'=>hash_file('sha256',$path)];
    }
    return hash('sha256',music_stem_recovery_json_v1(['fields'=>$post,'files'=>$files]));
}

function music_stem_recovery_initial_state_v1(array $manifest,int $owner,int $trackId): array
{
    $files=[];foreach($manifest['files'] as $i=>$file)$files[]=$file+['index'=>$i,'duration'=>0,
        'next_chunk'=>0,'total_chunks'=>(int)ceil($file['size']/$file['chunk_bytes']),'written'=>0,'complete'=>false,'chunk_hashes'=>[]];
    $rpp=$manifest['rpp'];
    return ['track_id'=>$trackId,'user_id'=>$owner,'files'=>$files,'total_bytes'=>array_sum(array_column($files,'size')),
        'expects_rpp'=>$rpp!==null,'requires_rpp'=>$manifest['requires_rpp'],'rpp_expected_size'=>$rpp['size']??0,
        'rpp_expected_name'=>$rpp['name']??'','rpp_fingerprint'=>$rpp['fingerprint']??'',
        'rpp_next_chunk'=>0,'rpp_total_chunks'=>$rpp?(int)ceil($rpp['size']/$rpp['chunk_bytes']):0,
        'rpp_chunk_bytes'=>$rpp['chunk_bytes']??0,'rpp_written'=>0,'rpp_chunk_hashes'=>[],'rpp_name'=>'','rpp_path'=>'',
        'created_at'=>time(),'recovery_stage'=>'uploading'];
}

/** Enter one serialized request. Null delegates to the unchanged v79 stage body. */
function music_stem_recovery_enter_v1(PDO $pdo,array $user,array $post,array $uploads): ?array
{
    if(($post['recovery_protocol']??null)!==MUSIC_STEM_RECOVERY_PROTOCOL_V1)throw new RuntimeException('Reload the current resumable importer.',422);
    $wid=music_stem_recovery_integer_v1($post['workspace_id']??null,1,2147483647);
    $trackId=music_stem_recovery_integer_v1($post['track_id']??null,1,2147483647);
    $id=$post['upload_id']??null;$action=$post['action']??null;$owner=(int)($user['id']??0);
    if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!is_string($action))throw new RuntimeException('Invalid saved import selection.',422);
    $fields=match($action){
        'probe','status','pause','resume','abort','review_prepare','save_open','save_rpp','save_db','save_finish'=>[],
        'list'=>['after'],
        'init'=>['zip_json','files_json','has_rpp','require_rpp','rpp_size','rpp_name','rpp_fingerprint','rpp_chunk_bytes','intake_session_id','target_revision','replace_existing'],
        'file_chunk'=>['file_index','chunk_index','total_chunks','chunk_bytes'],
        'rpp_chunk'=>['chunk_index','total_chunks','chunk_bytes'],
        'meta'=>['rpp_meta_json'],'review'=>['review_json'],'row_add','file_place'=>['file_index'],
        default=>throw new RuntimeException('Unsupported resumable import stage.',422),
    };
    if(array_diff(array_keys($post),['recovery_protocol','workspace_id','track_id','upload_id','action','csrf_token','operation_key',...$fields]))throw new RuntimeException('Unsupported import request fields.',422);
    foreach($post as $value)if((!is_string($value)&&!is_int($value))||(is_string($value)&&strlen($value)>524288))throw new RuntimeException('Invalid or oversized import request value.',422);
    if(!in_array($action,['file_chunk','rpp_chunk'],true)&&$uploads)throw new RuntimeException('Only a file chunk accepts uploaded bytes.',422);
    if(!music_stem_recovery_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable resumable project imports.',503);
    $scope=music_stem_recovery_scope_v1($pdo,$user,$wid,$trackId);
    $GLOBALS['VP3_STEM_RECOVERY_IDENTITY_V1']=['owner_user_id'=>$owner,'workspace_id'=>$wid,'track_id'=>$trackId,'recovery_protocol'=>MUSIC_STEM_RECOVERY_PROTOCOL_V1];
    if(in_array($action,['probe','init'],true))music_stem_recovery_expire_v1($pdo,$owner,$wid);
    if($action==='probe')return ['ok'=>true,'phase'=>'probe','recovery_protocol'=>MUSIC_STEM_RECOVERY_PROTOCOL_V1,
        'max_chunk_bytes'=>vp3_music_import_safe_chunk_v1(stem_chunk_bytes(),(string)ini_get('upload_max_filesize'),(string)ini_get('post_max_size')),
        'max_package_bytes'=>stem_max_package_bytes(),'lease_seconds'=>604800,
        'has_existing_project'=>$scope['has_existing_project'],'target_revision'=>hash('sha256',music_stem_recovery_json_v1(music_stem_recovery_baseline_v1($pdo,$scope)))];
    if($action==='list'){
        $after=music_stem_recovery_integer_v1($post['after']??0,0,2147483647);
        $q=$pdo->prepare('SELECT * FROM music_stem_recovery_v1 WHERE owner_user_id=? AND workspace_id=? AND track_id=? AND sequence_id>? ORDER BY sequence_id LIMIT 26');
        $q->execute([$owner,$wid,$trackId,$after]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$more=count($rows)>25;$rows=array_slice($rows,0,25);
        $items=array_map(static fn(array $row):array=>music_stem_recovery_projection_v1($pdo,$row,$scope),$rows);
        music_stem_recovery_scope_v1($pdo,$user,$wid,$trackId);
        return ['ok'=>true,'phase'=>'sessions','items'=>$items,'pagination'=>['next_after'=>$more?(int)end($rows)['sequence_id']:null,'has_more'=>$more,'returned'=>count($rows)]];
    }
    if($action==='status'){
        $row=music_stem_recovery_row_v1($pdo,$owner,$wid,$trackId,$id);if(!$row)throw new RuntimeException('This saved upload is unavailable.',404);
        $projection=music_stem_recovery_projection_v1($pdo,$row,$scope);
        music_stem_recovery_scope_v1($pdo,$user,$wid,$trackId);
        return ['ok'=>true,'phase'=>'status','recovery'=>$projection];
    }
    $key=$post['operation_key']??null;
    if(!is_string($key)||!preg_match('/\A[A-Za-z0-9:_-]{1,100}\z/D',$key))throw new RuntimeException('Use the stable identity for this import step.',422);
    $manifest=$action==='init'?music_stem_recovery_manifest_v1($post):null;
    if($manifest!==null){
        if(!is_string($post['target_revision']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$post['target_revision']))throw new RuntimeException('Review the current project before starting this import.',422);
        music_stem_recovery_integer_v1($post['replace_existing']??null,0,1);
    }
    if($manifest&&$manifest['intake_session_id']!==''){
        require_once __DIR__.'/music-intake-v1.php';
        $intake=music_intake_action_v1($pdo,$user,$wid,'read',['session_id'=>$manifest['intake_session_id']]);
        $saved=$intake['session']??[];
        if(($saved['status']??null)!=='committed'||($saved['receipt']['production_track_id']??null)!==$trackId
            ||music_stem_recovery_json_v1($saved['project']??null)!==music_stem_recovery_json_v1($manifest['zip']))
            throw new RuntimeException('The REAPER package no longer matches this exact intake song.',409);
    }
    $requestHash=music_stem_recovery_request_hash_v1($post,$uploads);
    if($pdo->inTransaction())throw new RuntimeException('Start this import step outside another transaction.',409);
    $pdo->beginTransaction();
    try{
        // Use the canonical workspace lock order before locking track/session.
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->prepare('UPDATE artist_workspaces_v181 SET id=id WHERE id=?')->execute([$wid]);
        $lock=$pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE id=?'.music_stem_recovery_lock_v1($pdo));$lock->execute([$wid]);
        if(!$lock->fetchColumn())throw new RuntimeException('The workspace is unavailable.',403);
        $scope=music_stem_recovery_scope_v1($pdo,$user,$wid,$trackId,true);
        $row=music_stem_recovery_row_v1($pdo,$owner,$wid,$trackId,$id,true);
        $new=$row===null;
        if($new){
            if($action!=='init')throw new RuntimeException('This saved upload is unavailable.',404);
            $baseline=music_stem_recovery_baseline_v1($pdo,$scope);
            if(!hash_equals($post['target_revision'],hash('sha256',music_stem_recovery_json_v1($baseline)))
                ||($scope['has_existing_project']&&music_stem_recovery_integer_v1($post['replace_existing'],0,1)!==1))
                throw new RuntimeException('The current project needs a new replacement review. No existing media was changed.',409);
            // Expired or terminal staging still occupies its reservation until
            // durable cleanup succeeds. A failed cleanup cannot free quota.
            $q=$pdo->prepare('SELECT manifest_json FROM music_stem_recovery_v1 WHERE owner_user_id=? AND cleaned_at IS NULL LIMIT 21');
            $q->execute([$owner]);$active=$q->fetchAll(PDO::FETCH_COLUMN);
            if(count($active)>=20)throw new RuntimeException('Finish or cancel an older import before starting another. Pending upload cleanup still counts toward the limit.',429);
            $reserved=array_sum(array_map(static fn(string $json):int=>(int)(music_stem_recovery_decode_v1($json)['total_bytes']??0),$active));
            if($reserved+$manifest['total_bytes']>max(stem_max_package_bytes(),2147483648))throw new RuntimeException('The active project staging quota is full. Cancel an older import before starting another.',429);
            $free=disk_free_space(STONEFELLOW_ROOT);if($free!==false&&$free<$manifest['total_bytes']*2+48*1024*1024)throw new RuntimeException('There is not enough server space for the staged project and its safe copy.',413);
            $manifestJson=music_stem_recovery_json_v1($manifest);$state=music_stem_recovery_initial_state_v1($manifest,$owner,$trackId);
            $pdo->prepare('INSERT INTO music_stem_recovery_v1(id,owner_user_id,workspace_id,track_id,manifest_json,manifest_hash,state_json,baseline_json,status,created_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id,$owner,$wid,$trackId,$manifestJson,hash('sha256',$manifestJson),music_stem_recovery_json_v1($state),
                    music_stem_recovery_json_v1($baseline),'uploading',time(),time()+604800]);
            $row=music_stem_recovery_row_v1($pdo,$owner,$wid,$trackId,$id,true);
            $dir=music_stem_recovery_directory_v1($owner,$id);if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Upload staging is unavailable.',503);
        }
        if($manifest!==null&&!hash_equals($row['manifest_hash'],hash('sha256',music_stem_recovery_json_v1($manifest))))throw new RuntimeException('This upload identity belongs to a different package. Its saved progress was preserved.',409);
        $GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1']=['pdo'=>$pdo,'user'=>$user,'scope'=>$scope,'row'=>$row,
            'action'=>$action,'key'=>$key,'request_hash'=>$requestHash,'replay'=>false,'post'=>$post];
        $q=$pdo->prepare('SELECT request_hash,response_json FROM music_stem_recovery_operations_v1 WHERE session_id=? AND operation_key=?');
        $q->execute([$id,$key]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){
            if(!hash_equals($prior['request_hash'],$requestHash))throw new RuntimeException('This import step already has different content. Recheck saved progress.',409);
            $GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1']['replay']=true;
            return array_replace(music_stem_recovery_decode_v1($prior['response_json']),['replayed'=>true]);
        }
        if($row['status']==='complete')return array_replace(music_stem_recovery_decode_v1($row['result_json']),['replayed'=>true]);
        if(in_array($row['status'],['cancelled','expired'],true))throw new RuntimeException('This import is no longer resumable. Its completed song was not removed.',410);
        if((int)$row['expires_at']<time()&&$action!=='abort')throw new RuntimeException('This staged import expired. Choose the package again to start a new upload.',410);
        if($action==='abort')return music_stem_recovery_cancel_v1();
        if(music_stem_recovery_baseline_v1($pdo,$scope)!==music_stem_recovery_decode_v1($row['baseline_json']))
            throw new RuntimeException('The song or project changed while this import was paused. Cancel this staging and review the current project before replacing it.',409);
        if($action==='pause'||$action==='resume'){
            if($action==='resume'&&!music_stem_recovery_storage_available_v1($row,music_stem_recovery_state_v1($row),music_stem_recovery_decode_v1($row['manifest_json'])))
                throw new RuntimeException('Previously acknowledged project files are unavailable. Cancel this staging and select the package again.',409);
            $status=$action==='pause'?'paused':'uploading';
            $pdo->prepare('UPDATE music_stem_recovery_v1 SET status=? WHERE id=?')->execute([$status,$id]);
            $GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1']['row']['status']=$status;
            return ['ok'=>true,'phase'=>$action==='pause'?'paused':'resumed'];
        }
        if($row['status']==='paused')throw new RuntimeException('This import is paused. Select Resume to continue.',409);
        $state=music_stem_recovery_state_v1($row);
        if($action==='init')return ['ok'=>true,'phase'=>'initialized','file_count'=>count($state['files']),
            'total_bytes'=>$state['total_bytes'],'expects_rpp'=>$state['expects_rpp']];
        if(in_array($action,['file_chunk','rpp_chunk'],true))return music_stem_recovery_chunk_v1($post,$uploads);
        $save=$state['save']??null;
        if($action==='save_open'&&empty($state['review_approved']))throw new RuntimeException('Review the parsed project and choose Save Import before saving.',409);
        if(in_array($action,['save_open','save_finish'],true))music_stem_recovery_verify_ready_v1($state,music_stem_recovery_decode_v1($row['manifest_json']),$row,$action==='save_finish');
        if(in_array($action,['meta','review_prepare','review'],true)&&is_array($save))throw new RuntimeException('The reviewed import is already being saved. Resume its saved stage.',409);
        if($action==='save_open'&&is_array($save))return ['ok'=>true,'phase'=>'save_open','replayed'=>true];
        if($action==='save_rpp'&&!empty($save['rpp_prepared']))return ['ok'=>true,'phase'=>'save_rpp','project_start'=>(float)$save['project_start'],'replayed'=>true];
        if($action==='save_db'&&(int)($save['project_id']??0)>0)return ['ok'=>true,'phase'=>'save_db','project_id'=>(int)$save['project_id'],'total_stems'=>count($state['files']),'replayed'=>true];
        if($action==='save_rpp'&&!is_array($save)||$action==='save_db'&&empty($save['rpp_prepared']))throw new RuntimeException('Resume the preceding project save stage first.',409);
        if(in_array($action,['row_add','file_place','save_finish'],true)&&((int)($save['project_id']??0)<1))throw new RuntimeException('Prepare the project before placing stems.',409);
        if(in_array($action,['row_add','file_place'],true)){
            $index=music_stem_recovery_integer_v1($post['file_index']??null,0,95);
            if($index!==(int)($save['next_index']??0))throw new RuntimeException('The stem placement index changed. Read saved progress before retrying.',409);
        }
        return null;
    }catch(Throwable $error){music_stem_recovery_rollback_v1();if($pdo->inTransaction())$pdo->rollBack();throw $error;}
}

function music_stem_recovery_chunk_v1(array $post,array $uploads): array
{
    $context=music_stem_recovery_context_v1();$state=music_stem_recovery_state_v1($context['row']);
    if(isset($state['save']))throw new RuntimeException('Uploaded files cannot change after project save begins.',409);
    $rpp=$context['action']==='rpp_chunk';$manifest=music_stem_recovery_decode_v1($context['row']['manifest_json']);
    $index=$rpp?null:music_stem_recovery_integer_v1($post['file_index']??null,0,95);
    $descriptor=$rpp?$manifest['rpp']:($manifest['files'][$index]??null);
    if(!$descriptor)throw new RuntimeException('This file is absent from the immutable manifest.',422);
    $number=music_stem_recovery_integer_v1($post['chunk_index']??null,0,32767);
    $chunks=(int)ceil($descriptor['size']/$descriptor['chunk_bytes']);
    if(music_stem_recovery_integer_v1($post['total_chunks']??null,1,32768)!==$chunks
        ||music_stem_recovery_integer_v1($post['chunk_bytes']??null,65536,PHP_INT_MAX)!==$descriptor['chunk_bytes']
        ||$number>=$chunks)throw new RuntimeException('The original chunk geometry changed. Reselect this exact file.',409);
    $safe=vp3_music_import_safe_chunk_v1(stem_chunk_bytes(),(string)ini_get('upload_max_filesize'),(string)ini_get('post_max_size'));
    if($descriptor['chunk_bytes']>$safe)throw new RuntimeException('The host upload limit changed. Cancel this staging and start a new upload at the current limit.',413);
    $file=$uploads['chunk']??[];$source=$file['tmp_name']??null;
    if(!is_string($source)||(int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($source))throw new RuntimeException('Send the actual file chunk again.',422);
    $required=min($descriptor['chunk_bytes'],$descriptor['size']-$number*$descriptor['chunk_bytes']);
    if(filesize($source)!==$required)throw new RuntimeException('This file chunk has the wrong length.',422);
    $digest=hash_file('sha256',$source);
    $current=$rpp?['next_chunk'=>$state['rpp_next_chunk'],'written'=>$state['rpp_written'],'chunk_hashes'=>$state['rpp_chunk_hashes']??[]]:$state['files'][$index];
    if($number<(int)$current['next_chunk']){
        if(($current['chunk_hashes'][$number]??null)!==$digest)throw new RuntimeException('A repeated chunk has different bytes. Saved data was preserved.',409);
        return ['ok'=>true,'phase'=>$rpp?'uploading_rpp':'uploading_stem','chunk_index'=>$number,'complete'=>(int)$current['next_chunk']===$chunks,
            'acknowledged_bytes'=>(int)$current['written'],'replayed'=>true]+($rpp?[]:['file_index'=>$index]);
    }
    if($number!==(int)$current['next_chunk'])throw new RuntimeException('Read saved progress before sending a later chunk.',409);
    $offset=(int)$current['written'];
    if($offset!==$number*$descriptor['chunk_bytes'])throw new RuntimeException('The saved file offset is inconsistent. Cancel and restart this staging.',409);
    $dir=music_stem_recovery_directory_v1((int)$context['row']['owner_user_id'],$context['row']['id']);
    $path=$rpp?$dir.'/project.rpp.part':$dir.'/stem-'.str_pad((string)$index,3,'0',STR_PAD_LEFT).'.'.strtolower(pathinfo($descriptor['name'],PATHINFO_EXTENSION));
    if(is_link($path))throw new RuntimeException('The upload path is unavailable.',409);
    $target=fopen($path,'c+b');$input=fopen($source,'rb');
    if(!$target||!$input){if(is_resource($target))fclose($target);if(is_resource($input))fclose($input);throw new RuntimeException('The server could not open the upload staging file.',503);}
    try{
        $length=fstat($target)['size'];
        if($length<$offset)throw new RuntimeException('Previously acknowledged bytes are missing. Cancel and restart this upload.',409);
        // A process may have copied bytes before its state transaction committed.
        if(!ftruncate($target,$offset)||fseek($target,$offset)!==0)throw new RuntimeException('The server could not restore the acknowledged upload offset.',503);
        if(stream_copy_to_stream($input,$target,$required)!==$required||!fflush($target))throw new RuntimeException('The chunk could not be saved. Read progress before retrying.',503);
        if(function_exists('fsync')&&!fsync($target))throw new RuntimeException('The chunk could not be synchronized to storage.',503);
    }finally{fclose($target);fclose($input);}
    $current['next_chunk']=$number+1;$current['written']=$offset+$required;$current['chunk_hashes'][]=$digest;
    $complete=$current['next_chunk']===$chunks;
    if($complete){
        $fingerprint=hash('sha256',"vp3-file-v1\n".$descriptor['size']."\n".$descriptor['chunk_bytes']."\n".implode("\n",$current['chunk_hashes']));
        if(!hash_equals($descriptor['fingerprint'],$fingerprint))throw new RuntimeException('The uploaded bytes do not match the selected file. Saved earlier chunks remain intact; cancel this staging and reselect the correct package.',409);
        clearstatcache(true,$path);if(filesize($path)!==$descriptor['size'])throw new RuntimeException('The completed upload length is inconsistent.',409);
        music_stem_recovery_verify_file_v1($path,$descriptor);
        if($rpp){
            $header=(string)file_get_contents($path,false,null,0,512);
            if(!vp3_music_import_rpp_valid_v1($descriptor['name'],$header,$descriptor['size']))throw new RuntimeException('The selected project is not a readable REAPER file.',422);
            if(!music_stem_recovery_copy_v1($path,$dir.'/project.rpp'))throw new RuntimeException('The server could not prepare the verified REAPER file.',503);
            $state['rpp_path']=$dir.'/project.rpp';$state['rpp_name']=preg_replace('/\.rpp-bak$/i','.rpp',$descriptor['name'])?:$descriptor['name'];
        }else $current['complete']=true;
    }
    if($rpp){$state['rpp_next_chunk']=$current['next_chunk'];$state['rpp_written']=$current['written'];$state['rpp_chunk_hashes']=$current['chunk_hashes'];}
    else $state['files'][$index]=$current;
    if(count(array_filter($state['files'],static fn(array $f):bool=>empty($f['complete'])))===0&&(!$state['expects_rpp']||!empty($state['rpp_path'])))$state['recovery_stage']='uploaded';
    music_stem_recovery_store_state_v1($state);
    return ['ok'=>true,'phase'=>$rpp?'uploading_rpp':'uploading_stem','chunk_index'=>$number,'complete'=>$complete,
        'acknowledged_bytes'=>$current['written']]+($rpp?[]:['file_index'=>$index]);
}

function music_stem_recovery_verify_file_v1(string $path,array $descriptor): void
{
    clearstatcache(true,$path);
    if(!is_file($path)||is_link($path)||filesize($path)!==$descriptor['size'])throw new RuntimeException('A verified import file is missing or changed. No project was replaced.',409);
    $handle=fopen($path,'rb');if(!$handle)throw new RuntimeException('The verified import file cannot be read.',409);
    $hashes=[];$remaining=$descriptor['size'];
    try{
        while($remaining>0){$chunk=min($descriptor['chunk_bytes'],$remaining);$hash=hash_init('sha256');$read=0;
            while($read<$chunk){$part=fread($handle,min(65536,$chunk-$read));if($part===false||$part==='')throw new RuntimeException('A verified import file became unreadable.',409);
                hash_update($hash,$part);$read+=strlen($part);}
            $hashes[]=hash_final($hash);$remaining-=$read;
        }
    }finally{fclose($handle);}
    $actual=hash('sha256',"vp3-file-v1\n".$descriptor['size']."\n".$descriptor['chunk_bytes']."\n".implode("\n",$hashes));
    if(!hash_equals($descriptor['fingerprint'],$actual))throw new RuntimeException('Stored import bytes changed after upload. No project was replaced.',409);
}

function music_stem_recovery_verify_ready_v1(array $state,array $manifest,array $row,bool $final): void
{
    $dir=music_stem_recovery_directory_v1((int)$row['owner_user_id'],$row['id']);$save=$state['save']??[];
    foreach($manifest['files'] as $index=>$file){
        if(empty($state['files'][$index]['complete']))throw new RuntimeException('Upload every declared stem before saving.',409);
        $path=$final
            ?STONEFELLOW_ROOT.'/uploads/stems/track-'.$row['track_id'].'/'.($save['import_token']??'').'/'.str_pad((string)($index+1),2,'0',STR_PAD_LEFT).'-'.$file['name']
            :$dir.'/stem-'.str_pad((string)$index,3,'0',STR_PAD_LEFT).'.'.strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
        music_stem_recovery_verify_file_v1($path,$file);
    }
    if($manifest['rpp']){
        $path=$final?STONEFELLOW_ROOT.'/'.ltrim((string)($save['project_path']??''),'/'):(string)($state['rpp_path']??'');
        music_stem_recovery_verify_file_v1($path,$manifest['rpp']);
    }
}

function music_stem_recovery_delete_unreferenced_v1(PDO $pdo,string $path,int $trackId,string $token): void
{
    if($token===''||str_contains($path,'..')||(!str_starts_with($path,'/uploads/stems/track-'.$trackId.'/'.$token.'/')
        &&!str_starts_with($path,'/uploads/projects/track-'.$trackId.'/'.$token.'-')))return;
    music_stem_recovery_remove_unused_v1($pdo,$path,$trackId);
}

/** Retained listening assets and all current readers protect their media. */
function music_stem_recovery_remove_unused_v1(PDO $pdo,string $path,int $trackId): void
{
    if(str_contains($path,'..')||(!str_starts_with($path,'/uploads/stems/track-'.$trackId.'/')
        &&!str_starts_with($path,'/uploads/projects/track-'.$trackId.'/')))return;
    foreach([['tracks','audio_path'],['artist_catalog_tracks_v181','audio_path'],['music_assets_v1','stored_path'],['track_projects','rpp_file_path'],['track_stems','file_path']] as [$table,$field]){
        $q=$pdo->prepare('SELECT 1 FROM '.$table.' WHERE '.$field.'=? LIMIT 1');$q->execute([$path]);if($q->fetchColumn())return;
    }
    $absolute=STONEFELLOW_ROOT.$path;
    if(is_link($absolute))throw new RuntimeException('An import cleanup path changed.',409);
    if(is_file($absolute)&&!unlink($absolute))throw new RuntimeException('An unused import file could not be removed yet.',503);
    stem_cleanup_empty_parent($path);
}

/** Derive every final/staging copy from durable server-owned state. */
function music_stem_recovery_cleanup_paths_v1(array $row): array
{
    $state=music_stem_recovery_decode_v1($row['state_json']);$save=$state['save']??[];
    if($row['status']==='complete')return array_values(array_filter($save['old_paths']??[],static fn($p):bool=>is_string($p)));
    $paths=$save['new_paths']??[];if(isset($save['pending_row']['relative']))$paths[]=$save['pending_row']['relative'];
    if(!empty($save['project_path']))$paths[]=$save['project_path'];
    $manifest=music_stem_recovery_decode_v1($row['manifest_json']);$token=(string)($save['import_token']??'');$trackId=(int)$row['track_id'];
    if($token==='recovery-'.$row['id']){
        foreach($manifest['files'] as $index=>$file)$paths[]='/uploads/stems/track-'.$trackId.'/'.$token.'/'.str_pad((string)($index+1),2,'0',STR_PAD_LEFT).'-'.$file['name'];
        if($manifest['rpp'])$paths[]='/uploads/projects/track-'.$trackId.'/'.$token.'-'.(preg_replace('/\.rpp-bak$/i','.rpp',$manifest['rpp']['name'])?:$manifest['rpp']['name']);
    }
    return array_values(array_unique($paths));
}

/** Terminal cleanup is retryable after a process dies on either side of commit.
 * The terminal status and original receipt are already durable; deletion and its
 * completion marker use the same workspace/session locks as ordinary mutations.
 */
function music_stem_recovery_clean_terminal_v1(PDO $pdo,int $owner,int $wid,int $trackId,string $id): void
{
    if($pdo->inTransaction())throw new LogicException('Terminal cleanup follows the committed import.');
    $pdo->beginTransaction();
    try{
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->prepare('UPDATE artist_workspaces_v181 SET id=id WHERE id=?')->execute([$wid]);
        $q=$pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE id=?'.music_stem_recovery_lock_v1($pdo));$q->execute([$wid]);$q->fetchColumn();
        $row=music_stem_recovery_row_v1($pdo,$owner,$wid,$trackId,$id,true);
        if(!$row||$row['cleaned_at']!==null||!in_array($row['status'],['complete','cancelled','expired'],true)){$pdo->rollBack();return;}
        foreach(music_stem_recovery_cleanup_paths_v1($row) as $path){
            music_stem_recovery_remove_unused_v1($pdo,(string)$path,$trackId);
            music_stem_recovery_remove_unused_v1($pdo,(string)$path.'.recovery.tmp',$trackId);
        }
        // The original final copy can leave its deterministic temp before a
        // rename; include it for completed receipts without deleting live media.
        $temporary=$row;$temporary['status']='cancelled';
        foreach(music_stem_recovery_cleanup_paths_v1($temporary) as $path)music_stem_recovery_remove_unused_v1($pdo,(string)$path.'.recovery.tmp',$trackId);
        $dir=music_stem_recovery_directory_v1($owner,$id);
        if(is_link($dir))throw new RuntimeException('The staging directory changed.',409);
        if(is_dir($dir)){
            foreach(scandir($dir)?:[] as $name){
                if($name==='.'||$name==='..')continue;$path=$dir.'/'.$name;
                if(is_link($path)||!is_file($path)||!unlink($path))throw new RuntimeException('Import staging could not be discarded yet.',503);
            }
            if(!rmdir($dir))throw new RuntimeException('Import staging cleanup is incomplete.',503);
        }
        $pdo->prepare('UPDATE music_stem_recovery_v1 SET cleaned_at=? WHERE id=?')->execute([time(),$id]);
        $pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
}

function music_stem_recovery_cancel_v1(): array
{
    $context=music_stem_recovery_context_v1();$pdo=$context['pdo'];$row=$context['row'];$state=music_stem_recovery_decode_v1($row['state_json']);$save=$state['save']??[];
    $trackId=(int)$row['track_id'];$ids=$save['new_stem_ids']??[];if(isset($save['pending_row']['id']))$ids[]=$save['pending_row']['id'];
    $q=$pdo->prepare('DELETE FROM track_stems WHERE id=? AND track_id=? AND workspace_id=? AND is_active=0');
    foreach(array_unique(array_map('intval',$ids)) as $id)$q->execute([$id,$trackId,(int)$row['workspace_id']]);
    if(!empty($save['created_project'])){
        $q=$pdo->prepare('SELECT * FROM track_projects WHERE track_id=? ORDER BY id');$q->execute([$trackId]);
        $projectHash=hash('sha256',music_stem_recovery_json_v1($q->fetchAll(PDO::FETCH_ASSOC)));
        $baseline=music_stem_recovery_decode_v1($row['baseline_json']);
        if($projectHash===$baseline['project'])$pdo->prepare('DELETE FROM track_projects WHERE id=? AND track_id=? AND workspace_id=? AND NOT EXISTS (SELECT 1 FROM track_stems WHERE project_id=?)')
            ->execute([(int)$save['project_id'],$trackId,(int)$row['workspace_id'],(int)$save['project_id']]);
    }
    $pdo->prepare("UPDATE music_stem_recovery_v1 SET status='cancelled' WHERE id=?")->execute([$row['id']]);
    $GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1']['row']['status']='cancelled';
    return ['ok'=>true,'phase'=>'aborted'];
}

/** Bounded cleanup takes the same workspace/session locks as active requests. */
function music_stem_recovery_expire_v1(PDO $pdo,int $owner,int $wid): void
{
    if($pdo->inTransaction())throw new LogicException('Expiry cleanup needs its own transaction.');
    $q=$pdo->prepare("SELECT id,track_id FROM music_stem_recovery_v1 WHERE owner_user_id=? AND workspace_id=? AND cleaned_at IS NULL AND ((status IN ('uploading','paused') AND expires_at<?) OR status IN ('complete','cancelled','expired')) ORDER BY sequence_id LIMIT 3");
    $q->execute([$owner,$wid,time()]);$candidates=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($candidates as $candidate){
        $pdo->beginTransaction();
        try{
            if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->prepare('UPDATE artist_workspaces_v181 SET id=id WHERE id=?')->execute([$wid]);
            $q=$pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE id=?'.music_stem_recovery_lock_v1($pdo));$q->execute([$wid]);
            $row=music_stem_recovery_row_v1($pdo,$owner,$wid,(int)$candidate['track_id'],$candidate['id'],true);
            if(!$row||$row['cleaned_at']!==null){$pdo->rollBack();continue;}
            if(in_array($row['status'],['uploading','paused'],true)){
                if((int)$row['expires_at']>=time()){$pdo->rollBack();continue;}
                $GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1']=['pdo'=>$pdo,'row'=>$row,'action'=>'expire'];
                music_stem_recovery_cancel_v1();
                $pdo->prepare("UPDATE music_stem_recovery_v1 SET status='expired' WHERE id=?")->execute([$row['id']]);
            }
            $pdo->commit();
            unset($GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1'],$GLOBALS['VP3_STEM_RECOVERY_CLEANUP_V1']);
            try{music_stem_recovery_clean_terminal_v1($pdo,$owner,$wid,(int)$row['track_id'],$row['id']);}
            catch(Throwable $error){error_log('Saved stem cleanup will retry: '.$error->getMessage());}
        }catch(Throwable $error){music_stem_recovery_rollback_v1();if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    }
}

/** Called by the real API before any success bytes leave the process. */
function music_stem_recovery_finish_v1(array $payload,int $status): array
{
    $context=music_stem_recovery_context_v1();if(!$context)return $payload;
    if($status>=400||empty($payload['ok'])){music_stem_recovery_rollback_v1();return $payload;}
    $pdo=$context['pdo'];$row=$context['row'];
    try{
        $scope=music_stem_recovery_scope_v1($pdo,$context['user'],(int)$row['workspace_id'],(int)$row['track_id'],true);
        if(($payload['phase']??null)==='complete'&&$row['status']!=='complete'){
            $state=music_stem_recovery_decode_v1($row['state_json']);$state['recovery_stage']='complete';
            $payload['project_id']=(int)($state['save']['project_id']??0);
            $payload['track_id']=(int)$row['track_id'];$payload['catalog_track_id']=(int)$scope['catalog']['id'];
            $payload['completed_at']=gmdate('c');
            $row['baseline_json']=music_stem_recovery_json_v1(music_stem_recovery_baseline_v1($pdo,$scope));
            $row['result_json']=music_stem_recovery_json_v1($payload);$row['state_json']=music_stem_recovery_json_v1($state);$row['status']='complete';
            $pdo->prepare("UPDATE music_stem_recovery_v1 SET status='complete',completed_at=?,result_json=?,state_json=?,baseline_json=? WHERE id=?")
                ->execute([time(),$row['result_json'],$row['state_json'],$row['baseline_json'],$row['id']]);
        }
        if(!$context['replay']){
            $count=$pdo->prepare('SELECT COUNT(*) FROM music_stem_recovery_operations_v1 WHERE session_id=?');$count->execute([$row['id']]);
            if((int)$count->fetchColumn()>=100000)throw new RuntimeException('This import exceeded its request limit. Recheck progress before continuing.',429);
            $pdo->prepare('INSERT INTO music_stem_recovery_operations_v1(session_id,operation_key,request_hash,response_json,created_at) VALUES(?,?,?,?,?)')
                ->execute([$row['id'],$context['key'],$context['request_hash'],music_stem_recovery_json_v1($payload),time()]);
        }
        // Use the latest durable state, including all v79 row writes in this transaction.
        $row=music_stem_recovery_row_v1($pdo,(int)$row['owner_user_id'],(int)$row['workspace_id'],(int)$row['track_id'],$row['id'],true);
        $payload['recovery']=music_stem_recovery_projection_v1($pdo,$row,$scope);
        $payload['recovery_protocol']=MUSIC_STEM_RECOVERY_PROTOCOL_V1;
        $pdo->commit();
        $cleanup=$GLOBALS['VP3_STEM_RECOVERY_CLEANUP_V1']??[];
        unset($GLOBALS['VP3_STEM_RECOVERY_CONTEXT_V1'],$GLOBALS['VP3_STEM_RECOVERY_CLEANUP_V1']);
        foreach($cleanup as $run)try{$run();}catch(Throwable $error){error_log('Completed stem cleanup deferred: '.$error->getMessage());}
        if(in_array($row['status'],['complete','cancelled','expired'],true)&&$row['cleaned_at']===null){
            try{music_stem_recovery_clean_terminal_v1($pdo,(int)$row['owner_user_id'],(int)$row['workspace_id'],(int)$row['track_id'],$row['id']);}
            catch(Throwable $error){error_log('Saved stem cleanup will retry: '.$error->getMessage());}
        }
        return $payload;
    }catch(Throwable $error){music_stem_recovery_rollback_v1();throw $error;}
}
