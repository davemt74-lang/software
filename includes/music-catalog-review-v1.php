<?php
declare(strict_types=1);

require_once __DIR__.'/music-song-metadata-v1.php';
require_once __DIR__.'/music-catalog.php';
require_once __DIR__.'/music-catalog-review-destination-v1.php';

const VP3_MUSIC_CATALOG_REVIEW_PROTOCOL_V1='vp3_music_catalog_review_v1';
const VP3_MUSIC_CATALOG_REVIEW_TTL_V1=900;

final class MusicCatalogReviewV1Exception extends RuntimeException
{
    public function __construct(public readonly string $publicCode,public readonly int $httpStatus,string $message,public readonly array $conflicts=[])
    {parent::__construct($message,$httpStatus);}
}
function vp3_music_catalog_review_error_v1(string $code,int $status,string $message,array $conflicts=[]): never
{throw new MusicCatalogReviewV1Exception($code,$status,$message,array_slice($conflicts,0,200));}
function vp3_music_catalog_review_fields_v1(array $input,array $allowed): void
{if(array_diff(array_keys($input),$allowed))vp3_music_catalog_review_error_v1('invalid_request',422,'Unsupported catalog review field.');}
function vp3_music_catalog_review_json_v1(mixed $value): string
{
    $sort=static function(mixed $v)use(&$sort):mixed{if(!is_array($v))return $v;if(!array_is_list($v))ksort($v,SORT_STRING);return array_map($sort,$v);};
    return json_encode($sort($value),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
function vp3_music_catalog_review_hash_v1(mixed $value): string{return hash('sha256',vp3_music_catalog_review_json_v1($value));}
function vp3_music_catalog_review_decode_v1(string $value): array
{
    if(strlen($value)>1048576)vp3_music_catalog_review_error_v1('preview_too_large',422,'The saved review is too large.');
    try{$out=json_decode($value,true,48,JSON_THROW_ON_ERROR);}catch(JsonException){$out=null;}
    if(!is_array($out))vp3_music_catalog_review_error_v1('source_unavailable',404,'The saved review is unavailable.');return $out;
}
function vp3_music_catalog_review_text_v1(mixed $value,int $length=120): string
{
    if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value))vp3_music_catalog_review_error_v1('invalid_request',422,'Use valid text for this review.');
    $value=trim(preg_replace('/\s+/u',' ',$value)??'');
    if(mb_strlen($value)>$length)vp3_music_catalog_review_error_v1('invalid_request',422,'The review text is too long.');return $value;
}
function vp3_music_catalog_review_safe_v1(mixed $value,int $limit=190): string
{return is_scalar($value)&&mb_check_encoding((string)$value,'UTF-8')?mb_substr(preg_replace('/[\x00-\x1f\x7f]/u',' ',(string)$value)??'',0,$limit):'';}
function vp3_music_catalog_review_id_v1(mixed $value,bool $optional=false): string
{
    try{return music_song_metadata_v1_id($value,'catalog identity',$optional);}catch(RuntimeException){vp3_music_catalog_review_error_v1('invalid_request',422,'Choose a valid canonical catalog identity.');}
}
function vp3_music_catalog_review_int_v1(mixed $value,bool $optional=false): int
{
    if(!is_int($value)||$value<($optional?0:1)||$value>2147483647)vp3_music_catalog_review_error_v1('invalid_request',422,'Choose a valid catalog identifier.');return $value;
}
function vp3_music_catalog_review_schema_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new LogicException('Install review storage outside a transaction.');
    music_catalog_receipt_schema_v1($pdo);
    $text=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'LONGTEXT':'TEXT';$tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_catalog_review_previews_v1 (id CHAR(32) NOT NULL PRIMARY KEY,workspace_id BIGINT NOT NULL,user_id BIGINT NOT NULL,context_json {$text} NOT NULL,preview_json {$text} NOT NULL,preview_hash CHAR(64) NOT NULL,created_at BIGINT NOT NULL,expires_at BIGINT NOT NULL,applied_request_key VARCHAR(64) NULL){$tail}");
}
function vp3_music_catalog_review_ready_v1(PDO $pdo): bool
{
    if(!music_song_metadata_v1_schema_ready($pdo))return false;
    try{
        $pdo->query('SELECT id,workspace_id,user_id,context_json,preview_json,preview_hash,created_at,expires_at,applied_request_key FROM music_catalog_review_previews_v1 WHERE 1=0');$pdo->query('SELECT request_kind,result_json FROM music_catalog_requests_v1 WHERE 1=0');
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            foreach($pdo->query('PRAGMA table_info(music_catalog_requests_v1)')->fetchAll(PDO::FETCH_ASSOC) as $column)if($column['name']==='catalog_track_id')return !(bool)$column['notnull'];
        }else{$q=$pdo->prepare('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');$q->execute(['music_catalog_requests_v1','catalog_track_id']);return $q->fetchColumn()==='YES';}
        return false;
    }catch(PDOException){return false;}
}
/** Lock persisted authority used by the canonical permission/entitlement readers. */
function vp3_music_catalog_review_authority_lock_v1(PDO $pdo,array $live,array $owner): void
{
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')return;
    $ids=array_values(array_unique([(int)$live['id'],(int)$owner['id']]));sort($ids,SORT_NUMERIC);$marks=implode(',',array_fill(0,count($ids),'?'));
    $roles=array_values(array_unique([(string)($live['role']??''),(string)($owner['role']??'')]));$packages=[];
    foreach(['user_account_types','user_plugin_installations','user_entitlement_grants','user_subscriptions'] as $table){
        $columns=music_song_metadata_v1_columns($pdo,$table);if(!in_array('user_id',$columns,true))continue;
        $q=$pdo->prepare('SELECT * FROM '.$table.' WHERE user_id IN ('.$marks.') ORDER BY user_id FOR UPDATE');$q->execute($ids);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){if($table==='user_account_types'&&isset($row['role']))$roles[]=$row['role'];if($table==='user_subscriptions'&&isset($row['package_id']))$packages[]=(int)$row['package_id'];}
    }
    $roles=array_values(array_unique($roles));sort($roles,SORT_STRING);
    if(music_song_metadata_v1_columns($pdo,'role_permissions')){
        $q=$pdo->prepare('SELECT role,permission_key FROM role_permissions WHERE role IN ('.implode(',',array_fill(0,count($roles),'?')).') ORDER BY role,permission_key FOR UPDATE');$q->execute($roles);$q->fetchAll();
    }
    $packages=array_values(array_unique($packages));sort($packages,SORT_NUMERIC);
    foreach($packages as $package){
        if(music_song_metadata_v1_columns($pdo,'subscription_packages')){$q=$pdo->prepare('SELECT id FROM subscription_packages WHERE id=? FOR UPDATE');$q->execute([$package]);$q->fetchAll();}
        if(music_song_metadata_v1_columns($pdo,'package_entitlements')){$q=$pdo->prepare('SELECT capability_key FROM package_entitlements WHERE package_id=? ORDER BY capability_key FOR UPDATE');$q->execute([$package]);$q->fetchAll();}
    }
}
function vp3_music_catalog_review_scope_v1(PDO $pdo,array $user,int $workspaceId,array $context=[],bool $lock=false): array
{
    if(!function_exists('music_workspace_resources_v330_can_manage'))require_once __DIR__.'/music-workspace-resources-v330.php';
    $actor=(int)($user['id']??0);vp3_music_catalog_review_fields_v1($context,['agent_id','conversation_id']);
    if($actor<1||$workspaceId<1||(function_exists('db')&&db()!==$pdo)||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)||($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']??null)!==null)vp3_music_catalog_review_error_v1('permission_denied',403,'Use your signed-in Music Workspace manager account.');
    $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1'.$suffix);$q->execute([$actor]);$live=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT * FROM artist_workspaces_v181 WHERE id=?'.$suffix);$q->execute([$workspaceId]);$workspace=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||!$workspace)vp3_music_catalog_review_error_v1('permission_denied',403,'This workspace is unavailable with current access.');
    $owner=(int)$workspace['artist_user_id'];
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1'.$suffix);$q->execute([$owner]);$ownerRow=$q->fetch(PDO::FETCH_ASSOC);
    if($lock&&music_song_metadata_v1_columns($pdo,'artist_team_members')){$q=$pdo->prepare('SELECT team_role FROM artist_team_members WHERE artist_user_id=? AND member_user_id=?'.$suffix);$q->execute([$owner,$actor]);$q->fetchAll();}
    if($lock&&$ownerRow)vp3_music_catalog_review_authority_lock_v1($pdo,$live,$ownerRow);
    if(!$ownerRow||!music_workspace_resources_v330_workspace_enabled($pdo,$workspaceId)||!music_workspace_resources_v330_can_manage($pdo,$workspaceId,'tracks',$live))vp3_music_catalog_review_error_v1('permission_denied',403,'Current owner or manager access is required.');
    if(!function_exists('has_permission')||!has_permission('account.access',$live))vp3_music_catalog_review_error_v1('permission_denied',403,'Current account access is required.');
    if($context){
        if(!is_int($context['agent_id']??null)||$context['agent_id']<0||!is_int($context['conversation_id']??null)||$context['conversation_id']<1)vp3_music_catalog_review_error_v1('permission_denied',403,'Use the current private Agent Chat.');
        require_once __DIR__.'/music-performance-v1.php';
        $chat=vp3_music_performance_scope_v1($pdo,$live,$context['agent_id'],$context['conversation_id']);$live=$chat['user'];
        if($context['agent_id']>0&&!user_data_policy_can_use_v236($pdo,$chat['principal'],$actor,'music_catalog',(string)$workspaceId,false))vp3_music_catalog_review_error_v1('permission_denied',403,'This Agent cannot use the workspace catalog.');
    }
    if(!vp3_music_catalog_review_ready_v1($pdo))vp3_music_catalog_review_error_v1('upgrade_required',503,'Run Database Upgrade to enable catalog review.');
    return ['owner_user_id'=>$actor,'workspace_id'=>$workspaceId,'workspace'=>['id'=>$workspaceId,'name'=>vp3_music_catalog_review_safe_v1($workspace['workspace_name']??'')],'user'=>$live,'workspace_row'=>$workspace,'context'=>$context];
}
function vp3_music_catalog_review_response_v1(array $scope,array $body): array
{return ['ok'=>true,'protocol'=>VP3_MUSIC_CATALOG_REVIEW_PROTOCOL_V1,'owner_user_id'=>$scope['owner_user_id'],'workspace'=>$scope['workspace']]+$body;}
function vp3_music_catalog_review_filters_v1(array $input): array
{
    vp3_music_catalog_review_fields_v1($input,['state','review','query','album_id','work_id','party_id']);
    $state=$input['state']??'active';$review=$input['review']??'all';
    if(!in_array($state,['active','draft','published','archived','all'],true)||!in_array($review,['all','credits','identifiers','artwork','audio','duplicates','integrity'],true))vp3_music_catalog_review_error_v1('invalid_request',422,'Choose supported review filters.');
    return ['state'=>$state,'review'=>$review,'query'=>vp3_music_catalog_review_text_v1($input['query']??''),'album_id'=>vp3_music_catalog_review_int_v1($input['album_id']??0,true),'work_id'=>vp3_music_catalog_review_id_v1($input['work_id']??'',true),'party_id'=>vp3_music_catalog_review_id_v1($input['party_id']??'',true)];
}
function vp3_music_catalog_review_cursor_v1(array $scope,array $filter,mixed $after,?string $cursor=null): mixed
{
    require_once __DIR__.'/agent-media-playback-secret-v1.php';
    $secret=vp3_media_playback_secret_v1();
    if($secret===null)vp3_music_catalog_review_error_v1('temporarily_unavailable',503,'Reopen your signed-in workspace before paging through this review.');
    $binding=vp3_music_catalog_review_hash_v1([$scope['owner_user_id'],$scope['workspace_id'],$scope['context'],$filter]);
    if($cursor===null){
        $body=rtrim(strtr(base64_encode(vp3_music_catalog_review_json_v1(['binding'=>$binding,'after'=>$after,'issued_at'=>time()])),'+/','-_'),'=');
        return 'mcr1.'.$body.'.'.hash_hmac('sha256','music-catalog-review-page-v1|'.$body,$secret);
    }
    if(strlen($cursor)>2048||!preg_match('/\Amcr1\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})\z/D',$cursor,$parts)||!hash_equals(hash_hmac('sha256','music-catalog-review-page-v1|'.($parts[1]??''),$secret),$parts[2]??''))vp3_music_catalog_review_error_v1('invalid_cursor',422,'Use the returned review cursor.');
    try{$decoded=json_decode(base64_decode(strtr($parts[1],'-_','+/'),true)?:'',true,8,JSON_THROW_ON_ERROR);}catch(JsonException){$decoded=null;}
    if(!is_array($decoded)||array_keys($decoded)!==['after','binding','issued_at']||!is_string($decoded['binding'])||!hash_equals($binding,$decoded['binding'])||!is_int($decoded['issued_at'])||$decoded['issued_at']>time()||$decoded['issued_at']<time()-3600)vp3_music_catalog_review_error_v1('invalid_cursor',422,'This cursor belongs to different review filters or scope, or has expired.');return $decoded['after'];
}

function vp3_music_catalog_review_begin_v1(PDO $pdo): void
{
    if($pdo->inTransaction())vp3_music_catalog_review_error_v1('request_conflict',409,'Use a separate catalog review transaction.');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');$pdo->beginTransaction();
}
function vp3_music_catalog_review_file_v1(?string $path,bool $assigned): array
{
    if($path)clearstatcache(true,$path);
    $available=$path!==null&&is_file($path)&&is_readable($path)&&filesize($path)>0;
    return ['assigned'=>$assigned,'available'=>$available,'bytes'=>$available?(int)filesize($path):null,'mtime'=>$available?(int)filemtime($path):null];
}
/** Internal facts only. No private metadata object is returned by public readers. */
function vp3_music_catalog_review_facts_v1(PDO $pdo,int $workspaceId,array $catalog,bool $lock=false): array
{
    if(!function_exists('artist_music_v185_resolve_audio'))require_once __DIR__.'/artist-music-v185.php';
    if(!function_exists('artist_media_v182_resolve_photo_file'))require_once __DIR__.'/artist-media-v182.php';
    $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $recording=music_song_metadata_v1_row($pdo,$workspaceId,(int)$catalog['id'],$lock);$work=null;$metadata=null;$invalid=false;$partyConflict=false;$parties=[];
    $mapping=music_song_metadata_v1_mapping_issue($pdo,$catalog);$source=null;$sourceId=(int)($catalog['source_track_id']??0);
    if($sourceId>0){$q=$pdo->prepare('SELECT * FROM tracks WHERE id=?'.$suffix);$q->execute([$sourceId]);$source=$q->fetch(PDO::FETCH_ASSOC)?:null;}
    if($recording){
        if((int)($recording['source_track_id']??0)!==$sourceId)$mapping='recording_backing_conflict';
        $work=music_song_metadata_v1_work_row($pdo,$workspaceId,(string)$recording['work_id'],$lock);
        if($work)try{
            $raw=music_song_metadata_v1_decode($recording['metadata_json']);$wm=music_song_metadata_v1_decode($work['metadata_json']);
            if(array_diff(['work_title','iswc','iswc_status','writers','publishers'],array_keys($wm))||array_diff(array_keys($wm),['work_title','iswc','iswc_status','writers','publishers']))throw new RuntimeException('Invalid stored composition.');
            $metadata=array_replace($raw,$wm,['work_id'=>$work['work_id'],'work_revision'=>(int)$work['revision']]);
            if(array_diff(array_keys(music_song_metadata_v1_defaults()),array_keys($metadata)))throw new RuntimeException('Incomplete stored metadata.');
            foreach(['writers','publishers','performers'] as $field){
                if(!is_array($metadata[$field])||!array_is_list($metadata[$field])||count($metadata[$field])>50)throw new RuntimeException('Invalid stored credits.');
                $seen=[];
                foreach($metadata[$field] as $credit){
                    if(!is_array($credit))throw new RuntimeException('Invalid stored credit.');
                    $id=music_song_metadata_v1_id($credit['party_id']??null,'credit',false);
                    foreach(['name'=>190,'ipi'=>32,'pro'=>120,'role'=>100] as $key=>$limit)music_song_metadata_v1_text($credit[$key]??null,$limit,'Credit');
                    $q=$pdo->prepare('SELECT party_id,name,ipi,pro FROM music_parties_v1 WHERE workspace_id=? AND party_id=?'.$suffix);$q->execute([$workspaceId,$id]);$party=$q->fetch(PDO::FETCH_ASSOC);
                    if(!$party||array_intersect_key($credit,array_flip(['party_id','name','ipi','pro']))!=$party)$partyConflict=true;
                    if($party)$parties[$id]=$party;
                    $identity=$id.'|'.$credit['role'];if(isset($seen[$identity]))$partyConflict=true;$seen[$identity]=true;
                }
            }
            $label=$metadata['label'];if(!is_array($label))throw new RuntimeException('Invalid label.');
            $labelId=music_song_metadata_v1_id($label['party_id']??null,'label');music_song_metadata_v1_text($label['name']??null,190,'Label');
            if($labelId!==''){$q=$pdo->prepare('SELECT party_id,name,ipi,pro FROM music_parties_v1 WHERE workspace_id=? AND party_id=?'.$suffix);$q->execute([$workspaceId,$labelId]);$party=$q->fetch(PDO::FETCH_ASSOC);if(!$party||$party['name']!==$label['name'])$partyConflict=true;if($party)$parties[$labelId]=$party;}
            elseif($label['name']!=='')$partyConflict=true;
        }catch(JsonException|RuntimeException $error){if($error instanceof PDOException)throw $error;$invalid=true;$metadata=null;}
    }
    $albumId=(int)($catalog['album_id']??0);$album=null;
    if($albumId>0){$q=$pdo->prepare('SELECT * FROM artist_catalog_albums_v181 WHERE workspace_id=? AND id=?'.$suffix);$q->execute([$workspaceId,$albumId]);$album=$q->fetch(PDO::FETCH_ASSOC)?:null;}
    $audio=vp3_music_catalog_review_file_v1(artist_music_v185_resolve_audio($pdo,$catalog),(string)($catalog['audio_path']??'')!=='');
    $photoId=(int)($catalog['cover_photo_id']??0);if($photoId<1&&$album)$photoId=(int)($album['cover_photo_id']??0);
    $photo=null;if($photoId>0){$q=$pdo->prepare('SELECT * FROM artist_catalog_photos_v181 WHERE workspace_id=? AND id=?'.$suffix);$q->execute([$workspaceId,$photoId]);$photo=$q->fetch(PDO::FETCH_ASSOC)?:null;}
    $artwork=vp3_music_catalog_review_file_v1($photoId>0?artist_media_v182_resolve_photo_file($pdo,$workspaceId,$photoId):null,$photoId>0||trim((string)($catalog['cover_path']??$album['cover_path']??''))!=='');
    $facts=['catalog'=>$catalog,'recording'=>$recording,'work'=>$work,'metadata'=>$metadata,'mapping'=>$mapping,'invalid'=>$invalid,'party_conflict'=>$partyConflict,'parties'=>$parties,'source'=>$source,'album'=>$album,'photo'=>$photo,'audio'=>$audio,'artwork'=>$artwork];
    $facts['fingerprint']=vp3_music_catalog_review_hash_v1(vp3_music_catalog_review_fence_v1($facts));return $facts;
}
function vp3_music_catalog_review_fence_v1(array $facts): array
{
    $r=$facts['recording'];$w=$facts['work'];$s=$facts['source'];$c=$facts['catalog'];
    return ['catalog_track_id'=>(int)$c['id'],'catalog_revision'=>music_catalog_revision($c),'recording_id'=>$r['recording_id']??null,'metadata_revision'=>$r?(int)$r['revision']:null,'metadata_hash'=>$r?hash('sha256',$r['metadata_json']):null,'work_id'=>$r['work_id']??null,'work_revision'=>$w?(int)$w['revision']:null,'work_hash'=>$w?hash('sha256',$w['metadata_json']):null,'source_track_id'=>$r?(int)($r['source_track_id']??0):null,'asset_id'=>$r['current_asset_id']??null,'archived_at'=>$r['archived_at']??null,'mapping'=>$facts['mapping'],'party_hash'=>vp3_music_catalog_review_hash_v1($facts['parties']),'field_hashes'=>array_map(static fn(string $field):string=>vp3_music_catalog_review_hash_v1($facts['metadata'][$field]??null),array_combine(['writers','publishers','performers','label'],['writers','publishers','performers','label'])),'source_hash'=>$s?vp3_music_catalog_review_hash_v1(array_intersect_key($s,array_flip(['id','workspace_id','is_published','visibility','audio_path']))):null,'album_hash'=>$facts['album']?music_catalog_revision($facts['album']):null,'photo_hash'=>$facts['photo']?music_catalog_revision($facts['photo']):null,'audio'=>$facts['audio'],'artwork'=>$facts['artwork']];
}

function vp3_music_catalog_review_action_v1(string $type,string $label,string $path,string $kind,int|string $id): array
{return ['type'=>$type,'label'=>$label,'url'=>function_exists('url')?url($path):$path,'target'=>['kind'=>$kind,'id'=>$id]];}
function vp3_music_catalog_review_editor_v1(int $workspaceId,int $catalogId,bool $archived=false): string
{return '/music-library.php?'.http_build_query(['workspace'=>$workspaceId,'tab'=>'tracks','edit'=>$catalogId]+($archived?['archived'=>1]:[]),'','&',PHP_QUERY_RFC3986).'#editor';}
function vp3_music_catalog_review_identifier_v1(?array $metadata,string $key): array
{
    if($metadata===null)return ['status'=>'unknown','value'=>''];
    try{[$value,$status]=music_song_metadata_v1_identifier($metadata[$key]??'',$metadata[$key.'_status']??'unknown',strtoupper($key));return ['status'=>$status,'value'=>$value];}
    catch(RuntimeException){return ['status'=>'invalid','value'=>''];}
}
/** Canonical identifiers are normalized on write. Legacy formatting is normalized in this exact query. */
function vp3_music_catalog_review_duplicate_v1(PDO $pdo,int $workspaceId,array $facts,string $key,string $value): array
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$alias=$key==='isrc'?'r':'w';
    $raw="JSON_EXTRACT({$alias}.metadata_json,'$.{$key}')";$status="JSON_EXTRACT({$alias}.metadata_json,'$.{$key}_status')";
    if($mysql){$raw='JSON_UNQUOTE('.$raw.')';$status='JSON_UNQUOTE('.$status.')';}
    $raw="CASE WHEN JSON_VALID({$alias}.metadata_json) THEN {$raw} ELSE NULL END";$status="CASE WHEN JSON_VALID({$alias}.metadata_json) THEN {$status} ELSE NULL END";
    foreach([' ','.','-'] as $remove)$raw="REPLACE({$raw},'{$remove}','')";
    foreach([9,10,13] as $char)$raw='REPLACE('.$raw.','.($mysql?'CHAR':'char').'('.$char."),'')";
    $where="{$alias}.workspace_id=? AND JSON_VALID({$alias}.metadata_json) AND {$status}='provided' AND UPPER({$raw})=?";
    if($key==='isrc'){
        $from='music_recordings_v1 r INNER JOIN artist_catalog_tracks_v181 c ON c.id=r.catalog_track_id AND c.workspace_id=r.workspace_id';
        $where.=' AND r.recording_id<>?';$args=[$workspaceId,$value,$facts['recording']['recording_id']];
        $select='r.recording_id AS identity,c.id AS catalog_track_id,c.title,r.archived_at';$order='c.id';
    }else{
        $from='music_works_v1 w';$where.=' AND w.work_id<>? AND EXISTS(SELECT 1 FROM music_recordings_v1 xr INNER JOIN artist_catalog_tracks_v181 xc ON xc.id=xr.catalog_track_id AND xc.workspace_id=xr.workspace_id WHERE xr.workspace_id=w.workspace_id AND xr.work_id=w.work_id)';
        $args=[$workspaceId,$value,$facts['work']['work_id']];$select='w.work_id AS identity,w.title';$order='w.work_id';
    }
    $q=$pdo->prepare('SELECT COUNT(*) FROM '.$from.' WHERE '.$where);$q->execute($args);$total=(int)$q->fetchColumn();
    $q=$pdo->prepare('SELECT '.$select.' FROM '.$from.' WHERE '.$where.' ORDER BY '.$order.' LIMIT 5');$q->execute($args);$related=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$related[]=['kind'=>$key==='isrc'?'recording':'work','id'=>$row['identity'],'title'=>vp3_music_catalog_review_safe_v1($row['title']),'catalog_track_id'=>isset($row['catalog_track_id'])?(int)$row['catalog_track_id']:null,'archived'=>$key==='isrc'?($row['archived_at']!==null):null];
    return ['related'=>$related,'related_total'=>$total];
}
function vp3_music_catalog_review_item_v1(PDO $pdo,int $workspaceId,array $facts,bool $duplicates=true): array
{
    $c=$facts['catalog'];$r=$facts['recording'];$w=$facts['work'];$m=$facts['metadata'];$id=(int)$c['id'];$archived=$r&&$r['archived_at']!==null;
    $editor=vp3_music_catalog_review_action_v1('open_song','Open song',vp3_music_catalog_review_editor_v1($workspaceId,$id,(bool)$archived),'catalog',$id);
    $repair=vp3_music_catalog_review_action_v1('repair_audio','Repair listening audio','/music-file-repair.php?'.http_build_query(['workspace'=>$workspaceId,'kind'=>'catalog','id'=>$id]),'catalog',$id);
    $actions=[$editor];$findings=[];$blockers=[];
    $add=static function(string $code,string $category,string $severity,string $message,?string $field=null,array $related=[],?int $relatedTotal=null,?array $action=null)use(&$findings,&$blockers,$editor):void{
        if($severity==='blocked')$blockers[]=$code;
        $findings[]=['code'=>$code,'category'=>$category,'severity'=>$severity,'field'=>$field,'message'=>$message,'related'=>$related,'related_total'=>$relatedTotal,'actions'=>[$action??$editor]];
    };
    if(!$r)$add('recording_unavailable','integrity','blocked','This catalog song has no canonical recording. Open the existing editor to review its identity.');
    elseif(!$w)$add('work_unavailable','integrity','blocked','The linked composition is unavailable in this workspace.');
    elseif($facts['invalid'])$add('metadata_unavailable','integrity','blocked','The stored recording metadata needs review before credits can change.');
    if($facts['mapping'])$add('mapping_conflict','integrity','blocked','The catalog and Player mapping needs review.');
    if($facts['party_conflict'])$add('party_details_conflict','integrity','blocked','Saved contributor facts differ from their canonical party records.');
    if((int)($c['album_id']??0)>0&&!$facts['album'])$add('album_unavailable','integrity','blocked','The selected album is unavailable in this workspace.');
    if(trim((string)($c['title']??''))==='')$add('title_not_entered','integrity','warning','No song title has been entered.','title');
    if($m!==null){
        foreach(['writers','publishers','performers'] as $field){
            if(!$m[$field])$add($field.'_not_entered','credits','info','No '.$field.' have been entered. Add known credits or leave this detail unknown.',$field);
            elseif($field!=='performers')foreach(['ipi'=>'IPI / CAE','pro'=>'PRO / CMO'] as $key=>$name)if(array_filter($m[$field],static fn(array $p):bool=>$p[$key]===''))$add($field.'_'.$key.'_not_entered','credits','info','Some '.$field.' have no '.$name.' entered. This optional detail may remain unknown.',$field);
        }
        if(($m['label']['party_id']??'')==='')$add('label_not_entered','credits','info','No label has been entered. This does not imply a rights or payment problem.','label');
    }
    $identifiers=[];$duplicateState=$duplicates?'checked':'not_rechecked';
    foreach(['isrc','iswc'] as $key){
        $identity=vp3_music_catalog_review_identifier_v1($m,$key);$identifiers[$key]=$identity;
        if($m!==null&&$identity['status']==='unknown')$add($key.'_unknown','identifiers','info',strtoupper($key).' is unknown or has not been entered.',$key);
        if($identity['status']==='invalid')$add($key.'_format_invalid','identifiers','warning','The saved '.strtoupper($key).' and its status are inconsistent. Format checks do not establish registration.',$key);
        if($duplicates&&$identity['status']==='provided'&&$r&&$w){
            try{$dup=vp3_music_catalog_review_duplicate_v1($pdo,$workspaceId,$facts,$key,$identity['value']);if($dup['related_total']>0)$add('possible_duplicate_'.$key,'duplicates','warning','This provided '.strtoupper($key).' also occurs on another canonical '.($key==='isrc'?'recording':'composition').'. Review the identities; no merge is inferred.',$key,$dup['related'],$dup['related_total']);}
            catch(PDOException){$duplicateState='unavailable';}
        }
    }
    if(!$facts['audio']['available']){$add('listening_audio_unavailable','audio','warning',$facts['audio']['assigned']?'The assigned listening audio is missing or unreadable.':'No listening audio is assigned.','audio',[],null,$repair);$actions[]=$repair;}
    if(!$facts['artwork']['assigned'])$add('artwork_not_assigned','artwork','info','No song or album artwork is assigned.','artwork');
    elseif(!$facts['artwork']['available'])$add('artwork_unavailable','artwork','warning','The assigned song or album artwork is missing or unreadable.','artwork');
    $published=(int)($c['is_published']??0)===1;$backingPublished=(int)($facts['source']['is_published']??1)===1;
    $visibility=(string)($c['visibility']??'');$audienceValid=function_exists('valid_visibility')&&valid_visibility($visibility);$audienceMatches=!$facts['source']||($facts['source']['visibility']??'')===$visibility;
    if($published&&!$backingPublished)$add('player_unpublished','integrity','warning','The catalog song is published but its Player recording is unpublished.');
    if(!$audienceValid||!$audienceMatches)$add('audience_mismatch','integrity','warning','Set matching, valid audiences for the catalog and Player recording.');
    $state='ready';$reasons=[];
    if($archived){$state='archived';$reasons=['Restore this recording as a draft.'];}
    elseif($blockers){$state='unavailable';$reasons=['Review the saved recording identity and metadata.'];}
    elseif(!$facts['audio']['available']){$state='unavailable';$reasons=['Add or repair the listening audio.'];}
    elseif(!$published){$state='draft';$reasons=['This recording is a draft.'];}
    elseif(!$backingPublished||!$audienceValid||!$audienceMatches){$state='unavailable';$reasons=['Review Player publication and audience.'];}
    $hasTitle=trim((string)($c['title']??''))!=='';
    $readiness=['catalog'=>['state'=>$archived?'archived':($hasTitle?'ready':'draft'),'ready'=>!$archived&&$hasTitle,'reasons'=>$hasTitle?[]:['Add a recording title.']],'playback'=>['state'=>$state,'ready'=>$state==='ready','reasons'=>$reasons]];
    if($facts['album'])$actions[]=vp3_music_catalog_review_action_v1('open_album','Open album','/music-library.php?'.http_build_query(['workspace'=>$workspaceId,'tab'=>'albums','edit'=>(int)$facts['album']['id']]).'#editor','album',(int)$facts['album']['id']);
    return ['catalog_track_id'=>$id,'source_track_id'=>(int)($c['source_track_id']??0)?:null,'recording_id'=>$r['recording_id']??null,'work_id'=>$w['work_id']??null,'catalog_revision'=>music_catalog_revision($c),'metadata_revision'=>$r?(int)$r['revision']:null,'work_revision'=>$w?(int)$w['revision']:null,'revision_fingerprint'=>$facts['fingerprint'],'title'=>vp3_music_catalog_review_safe_v1($c['title']??''),'recording_version'=>vp3_music_catalog_review_safe_v1($m['recording_version']??'',120),'album'=>['id'=>(int)($c['album_id']??0)?:null,'title'=>vp3_music_catalog_review_safe_v1($facts['album']['title']??$c['album']??'')],'archived'=>(bool)$archived,'published'=>$published,'selectable'=>$r!==null&&$w!==null&&$m!==null&&!$blockers,'selection_blockers'=>array_values(array_unique($blockers)),'identifiers'=>$identifiers,'readiness'=>$readiness,'findings'=>$findings,'actions'=>$actions,'checks'=>['metadata'=>$m===null?'unavailable':'available','audio'=>'checked','artwork'=>'checked','duplicates'=>$duplicateState]];
}
function vp3_music_catalog_review_filter_scope_v1(PDO $pdo,int $workspaceId,array $filters): void
{
    foreach(['album_id'=>['artist_catalog_albums_v181','id'],'work_id'=>['music_works_v1','work_id'],'party_id'=>['music_parties_v1','party_id']] as $key=>[$table,$column])if($filters[$key]){
        $q=$pdo->prepare('SELECT '.$column.' FROM '.$table.' WHERE workspace_id=? AND '.$column.'=?');$q->execute([$workspaceId,$filters[$key]]);if(!$q->fetchColumn())vp3_music_catalog_review_error_v1('source_unavailable',404,'A selected review filter is unavailable in this workspace.');
    }
}
function vp3_music_catalog_review_matches_v1(array $facts,array $item,array $filters): bool
{
    if($filters['party_id']!==''&&!isset($facts['parties'][$filters['party_id']]))return false;
    if($filters['review']!=='all'&&!in_array($filters['review'],array_column($item['findings'],'category'),true))return false;
    if($filters['query']==='')return true;
    $query=mb_strtolower($filters['query']);
    foreach([$item['title'],$item['recording_version'],$item['album']['title'],$facts['metadata']['work_title']??''] as $text)if(mb_strpos(mb_strtolower($text),$query)!==false)return true;
    $needle=strtoupper(preg_replace('/[\s.\-]+/u','',$filters['query'])??'');
    foreach($item['identifiers'] as $id)if($needle!==''&&$id['status']==='provided'&&str_contains($id['value'],$needle))return true;
    return in_array(strtolower($filters['query']),[$item['recording_id'],$item['work_id']],true);
}
/** Completed-page recheck prevents an earlier item from surviving a later revocation. */
function vp3_music_catalog_review_final_v1(PDO $pdo,array $scope,array $fingerprints): array
{
    foreach($fingerprints as $id=>$fingerprint){
        $catalog=music_song_metadata_v1_catalog($pdo,$scope['workspace_id'],(int)$id);
        if(!$catalog)vp3_music_catalog_review_error_v1('source_unavailable',404,'A catalog item changed while the review was read. Refresh the review.');
        $facts=vp3_music_catalog_review_facts_v1($pdo,$scope['workspace_id'],$catalog);
        if(!hash_equals($fingerprint,$facts['fingerprint']))vp3_music_catalog_review_error_v1('request_conflict',409,'A catalog item changed while the review was read. Refresh the review.');
    }
    return vp3_music_catalog_review_scope_v1($pdo,$scope['user'],$scope['workspace_id'],$scope['context']);
}
/** Revalidate every disclosed duplicate label; related sources can move independently. */
function vp3_music_catalog_review_related_final_v1(PDO $pdo,int $workspaceId,array $items): void
{
    $seen=[];
    foreach($items as $item)foreach($item['findings'] as $finding)foreach($finding['related'] as $related){
        $key=$related['kind'].':'.$related['id'];if(isset($seen[$key]))continue;$seen[$key]=true;
        if($related['kind']==='recording'){
            $q=$pdo->prepare('SELECT r.recording_id AS identity,c.id AS catalog_track_id,c.title,r.archived_at,r.metadata_json FROM music_recordings_v1 r INNER JOIN artist_catalog_tracks_v181 c ON c.id=r.catalog_track_id AND c.workspace_id=r.workspace_id WHERE r.workspace_id=? AND r.recording_id=?');$q->execute([$workspaceId,$related['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
            $current=$row?['kind'=>'recording','id'=>$row['identity'],'title'=>vp3_music_catalog_review_safe_v1($row['title']),'catalog_track_id'=>(int)$row['catalog_track_id'],'archived'=>$row['archived_at']!==null]:null;
        }else{
            $q=$pdo->prepare('SELECT work_id,title,metadata_json FROM music_works_v1 WHERE workspace_id=? AND work_id=?');$q->execute([$workspaceId,$related['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);$current=$row?['kind'=>'work','id'=>$row['work_id'],'title'=>vp3_music_catalog_review_safe_v1($row['title']),'catalog_track_id'=>null,'archived'=>null]:null;
        }
        if($current===null)vp3_music_catalog_review_error_v1('source_unavailable',404,'A related catalog source changed. Refresh this review.');
        $field=$finding['field'];if(in_array($field,['isrc','iswc'],true)){try{$identifier=vp3_music_catalog_review_identifier_v1(music_song_metadata_v1_decode($row['metadata_json']),$field);}catch(JsonException|RuntimeException){$identifier=['status'=>'invalid','value'=>''];}if($identifier['status']!=='provided'||$identifier['value']!==$item['identifiers'][$field]['value'])vp3_music_catalog_review_error_v1('request_conflict',409,'Related identifier evidence changed. Refresh this review.');}
        if(!hash_equals(vp3_music_catalog_review_hash_v1($related),vp3_music_catalog_review_hash_v1($current)))vp3_music_catalog_review_error_v1('request_conflict',409,'A related catalog source changed. Refresh this review.');
    }
}
function vp3_music_catalog_review_list_v1(PDO $pdo,array $user,int $workspaceId,array $filters=[],?string $cursor=null,array $context=[]): array
{
    if($pdo->inTransaction())vp3_music_catalog_review_error_v1('request_conflict',409,'Read catalog review outside a write transaction.');
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);$filters=vp3_music_catalog_review_filters_v1($filters);vp3_music_catalog_review_filter_scope_v1($pdo,$workspaceId,$filters);
    $after=$cursor===null?0:vp3_music_catalog_review_cursor_v1($scope,$filters,null,$cursor);if(!is_int($after)||$after<0)vp3_music_catalog_review_error_v1('invalid_cursor',422,'Use the returned catalog cursor.');
    $where='c.workspace_id=?';$args=[$workspaceId];
    if($filters['state']!=='all')$where.=$filters['state']==='archived'?' AND r.archived_at IS NOT NULL':' AND r.archived_at IS NULL';
    if(in_array($filters['state'],['draft','published'],true)){$where.=' AND c.is_published=?';$args[]=$filters['state']==='published'?1:0;}
    foreach(['album_id'=>'c.album_id','work_id'=>'r.work_id'] as $key=>$field)if($filters[$key]){$where.=' AND '.$field.'=?';$args[]=$filters[$key];}
    $from='artist_catalog_tracks_v181 c LEFT JOIN music_recordings_v1 r ON r.workspace_id=c.workspace_id AND r.catalog_track_id=c.id';
    $q=$pdo->prepare('SELECT COUNT(*) FROM '.$from.' WHERE '.$where);$q->execute($args);$total=(int)$q->fetchColumn();
    $q=$pdo->prepare('SELECT c.* FROM '.$from.' WHERE '.$where.' AND c.id>? ORDER BY c.id LIMIT 1001');$q->execute([...$args,$after]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $items=[];$fingerprints=[];$checked=0;$first=null;$last=null;$unavailable=0;$duplicates='workspace';
    foreach($rows as $catalog){
        if($checked>=1000||count($items)>=25)break;
        ++$checked;$last=(int)$catalog['id'];$first??=$last;$facts=vp3_music_catalog_review_facts_v1($pdo,$workspaceId,$catalog);$item=vp3_music_catalog_review_item_v1($pdo,$workspaceId,$facts);
        if($item['checks']['metadata']==='unavailable'||$item['checks']['duplicates']==='unavailable')++$unavailable;if($item['checks']['duplicates']==='unavailable')$duplicates='unavailable';
        if(vp3_music_catalog_review_matches_v1($facts,$item,$filters)){$items[]=$item;$fingerprints[$last]=$facts['fingerprint'];}
    }
    $more=$checked<count($rows);$matching=null;if($filters['review']==='all'&&$filters['query']===''&&$filters['party_id']==='')$matching=$total;elseif($after===0&&!$more&&$unavailable===0)$matching=count($items);
    $scope=vp3_music_catalog_review_final_v1($pdo,$scope,$fingerprints);vp3_music_catalog_review_related_final_v1($pdo,$workspaceId,$items);vp3_music_catalog_review_filter_scope_v1($pdo,$workspaceId,$filters);$scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);
    return vp3_music_catalog_review_response_v1($scope,['checked_at'=>time(),'filters'=>$filters,'items'=>$items,'pagination'=>['limit'=>25,'returned'=>count($items),'has_more'=>$more,'next_cursor'=>$more?vp3_music_catalog_review_cursor_v1($scope,$filters,$last):null],'coverage'=>['candidate_limit'=>1000,'checked_candidates'=>$checked,'window'=>['after_catalog_id'=>$after,'first_catalog_id'=>$first,'last_catalog_id'=>$last],'eligible_catalog_total'=>$total,'matching_total'=>$matching,'scan_complete'=>!$more,'unavailable_candidates'=>$unavailable,'duplicate_check'=>$duplicates]]);
}
function vp3_music_catalog_review_reference_v1(array $reference): array
{
    vp3_music_catalog_review_fields_v1($reference,['kind','id']);$kind=$reference['kind']??null;
    if(!in_array($kind,['catalog','recording'],true))vp3_music_catalog_review_error_v1('invalid_request',422,'Choose an exact catalog or recording reference.');
    return ['kind'=>$kind,'id'=>$kind==='catalog'?vp3_music_catalog_review_int_v1($reference['id']??null):vp3_music_catalog_review_id_v1($reference['id']??null)];
}
function vp3_music_catalog_review_read_v1(PDO $pdo,array $user,int $workspaceId,array $reference,array $context=[]): array
{
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);$reference=vp3_music_catalog_review_reference_v1($reference);$id=$reference['id'];
    if($reference['kind']==='recording'){$q=$pdo->prepare('SELECT catalog_track_id FROM music_recordings_v1 WHERE workspace_id=? AND recording_id=?');$q->execute([$workspaceId,$id]);$id=(int)$q->fetchColumn();}
    $catalog=music_song_metadata_v1_catalog($pdo,$workspaceId,(int)$id);if(!$catalog)vp3_music_catalog_review_error_v1('source_unavailable',404,'This catalog item is unavailable.');
    $facts=vp3_music_catalog_review_facts_v1($pdo,$workspaceId,$catalog);$item=vp3_music_catalog_review_item_v1($pdo,$workspaceId,$facts);$scope=vp3_music_catalog_review_final_v1($pdo,$scope,[(int)$id=>$facts['fingerprint']]);vp3_music_catalog_review_related_final_v1($pdo,$workspaceId,[$item]);$scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);
    return vp3_music_catalog_review_response_v1($scope,['checked_at'=>time(),'item'=>$item]);
}
function vp3_music_catalog_review_read_refs_v1(PDO $pdo,array $user,int $workspaceId,array $references,array $context=[]): array
{
    if(!array_is_list($references)||count($references)>25)vp3_music_catalog_review_error_v1('invalid_request',422,'Use up to 25 exact saved catalog references.');
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);$items=[];$seen=[];$fingerprints=[];$counts=['unchanged'=>0,'stale'=>0,'unavailable'=>0];
    foreach($references as $ref){
        if(!is_array($ref))vp3_music_catalog_review_error_v1('invalid_request',422,'Invalid saved catalog reference.');vp3_music_catalog_review_fields_v1($ref,['catalog_track_id','revision_fingerprint']);$id=vp3_music_catalog_review_int_v1($ref['catalog_track_id']??null);$hash=$ref['revision_fingerprint']??null;
        if(isset($seen[$id])||!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))vp3_music_catalog_review_error_v1('invalid_request',422,'Use unique exact saved catalog references.');$seen[$id]=true;
        $catalog=music_song_metadata_v1_catalog($pdo,$workspaceId,$id);$status='unavailable';$item=null;
        if($catalog){$facts=vp3_music_catalog_review_facts_v1($pdo,$workspaceId,$catalog);$fingerprints[$id]=$facts['fingerprint'];$status=hash_equals($hash,$facts['fingerprint'])?'unchanged':'stale';$item=vp3_music_catalog_review_item_v1($pdo,$workspaceId,$facts,false);}
        ++$counts[$status];$items[]=['reference'=>$ref,'status'=>$status,'item'=>$item];
    }
    $scope=vp3_music_catalog_review_final_v1($pdo,$scope,$fingerprints);
    return vp3_music_catalog_review_response_v1($scope,['checked_at'=>time(),'items'=>$items,'coverage'=>['scope'=>'saved_references','requested_count'=>count($references),'resolved_count'=>count($references)-$counts['unavailable'],'unchanged_count'=>$counts['unchanged'],'stale_count'=>$counts['stale'],'unavailable_count'=>$counts['unavailable'],'full_catalog_scan'=>false,'duplicate_check'=>'not_rechecked']]);
}

function vp3_music_catalog_review_lookup_row_v1(array $row,string $entity): array
{
    if($entity==='party')return ['party_id'=>$row['party_id'],'name'=>vp3_music_catalog_review_safe_v1($row['name']),'ipi'=>vp3_music_catalog_review_safe_v1($row['ipi'],32),'pro'=>vp3_music_catalog_review_safe_v1($row['pro'],120)];
    if($entity==='album')return ['album_id'=>(int)$row['id'],'title'=>vp3_music_catalog_review_safe_v1($row['title']),'catalog_revision'=>music_catalog_revision($row)];
    try{$metadata=music_song_metadata_v1_decode($row['metadata_json']);$identifier=vp3_music_catalog_review_identifier_v1($metadata,'iswc');}catch(JsonException|RuntimeException){$identifier=['status'=>'invalid','value'=>''];}
    return ['work_id'=>$row['work_id'],'title'=>vp3_music_catalog_review_safe_v1($row['title']),'revision'=>(int)$row['revision'],'iswc'=>$identifier['value'],'iswc_status'=>$identifier['status']];
}
function vp3_music_catalog_review_lookup_v1(PDO $pdo,array $user,int $workspaceId,string $entity,string $query='',?string $cursor=null,array $selectedIds=[]): array
{
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId);$query=vp3_music_catalog_review_text_v1($query);
    if(!in_array($entity,['party','work','album'],true)||!array_is_list($selectedIds)||count($selectedIds)>100)vp3_music_catalog_review_error_v1('invalid_request',422,'Choose a supported bounded lookup.');
    [$table,$column,$label]=match($entity){'party'=>['music_parties_v1','party_id','name'],'work'=>['music_works_v1','work_id','title'],'album'=>['artist_catalog_albums_v181','id','title']};
    $where='workspace_id=?';$args=[$workspaceId];$binding=['entity'=>$entity,'query'=>$query];
    if($cursor!==null){$after=vp3_music_catalog_review_cursor_v1($scope,$binding,null,$cursor);if(!is_array($after)||array_keys($after)!==['id','label']||!is_string($after['label']))vp3_music_catalog_review_error_v1('invalid_cursor',422,'Use the returned lookup cursor.');$afterId=$entity==='album'?vp3_music_catalog_review_int_v1($after['id']):vp3_music_catalog_review_id_v1($after['id']);$where.=' AND ('.$label.'>? OR ('.$label.'=? AND '.$column.'>?))';array_push($args,$after['label'],$after['label'],$afterId);}
    if($query!==''){
        $needle='%'.str_replace(['!','%','_'],['!!','!%','!_'],mb_strtolower($query)).'%';$fields=$entity==='party'?['name','ipi','pro']:['title'];$clauses=[];
        foreach($fields as $field){$clauses[]="LOWER({$field}) LIKE ? ESCAPE '!'";$args[]=$needle;}$where.=' AND ('.implode(' OR ',$clauses).')';
    }
    $q=$pdo->prepare('SELECT * FROM '.$table.' WHERE '.$where.' ORDER BY '.$label.','.$column.' LIMIT 26');$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$more=count($rows)>25;$rows=array_slice($rows,0,25);$items=[];$fences=[];
    foreach($rows as $row){$items[]=vp3_music_catalog_review_lookup_row_v1($row,$entity);$fences[(string)$row[$column]]=vp3_music_catalog_review_hash_v1($row);}
    $selected=[];$seen=[];
    foreach($selectedIds as $id){$id=$entity==='album'?vp3_music_catalog_review_int_v1($id):vp3_music_catalog_review_id_v1($id);if(isset($seen[$id]))vp3_music_catalog_review_error_v1('invalid_request',422,'Use unique selected lookup identities.');$seen[$id]=true;
        $q=$pdo->prepare('SELECT * FROM '.$table.' WHERE workspace_id=? AND '.$column.'=?');$q->execute([$workspaceId,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)vp3_music_catalog_review_error_v1('source_unavailable',404,'A selected lookup item is unavailable.');$selected[]=vp3_music_catalog_review_lookup_row_v1($row,$entity);$fences[(string)$id]=vp3_music_catalog_review_hash_v1($row);
    }
    foreach($fences as $id=>$hash){$q=$pdo->prepare('SELECT * FROM '.$table.' WHERE workspace_id=? AND '.$column.'=?');$q->execute([$workspaceId,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row||!hash_equals($hash,vp3_music_catalog_review_hash_v1($row)))vp3_music_catalog_review_error_v1('request_conflict',409,'Lookup details changed. Search again.');}
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId);$last=$rows?end($rows):null;
    return vp3_music_catalog_review_response_v1($scope,['checked_at'=>time(),'entity'=>$entity,'query'=>$query,'items'=>$items,'selected'=>$selected,'pagination'=>['limit'=>25,'returned'=>count($items),'has_more'=>$more,'next_cursor'=>$more?vp3_music_catalog_review_cursor_v1($scope,$binding,['id'=>$entity==='album'?(int)$last[$column]:$last[$column],'label'=>$last[$label]]):null]]);
}
function vp3_music_catalog_review_selection_v1(array $selection): array
{
    vp3_music_catalog_review_fields_v1($selection,['recording_ids']);$ids=$selection['recording_ids']??null;
    if(!is_array($ids)||!array_is_list($ids)||count($ids)<1||count($ids)>100)vp3_music_catalog_review_error_v1('invalid_request',422,'Select between 1 and 100 exact recordings.');
    $ids=array_map(static fn($id):string=>vp3_music_catalog_review_id_v1($id),$ids);if(count(array_unique($ids))!==count($ids))vp3_music_catalog_review_error_v1('invalid_request',422,'Select each recording only once.');sort($ids,SORT_STRING);return $ids;
}
function vp3_music_catalog_review_change_v1(PDO $pdo,int $workspaceId,array $input): array
{
    vp3_music_catalog_review_fields_v1($input,['operation','from_party_id','fields','replacement']);
    $fields=$input['fields']??null;$replacement=$input['replacement']??null;
    if(($input['operation']??null)!=='replace_party'||!is_array($fields)||!array_is_list($fields)||!$fields||count($fields)>4||array_diff($fields,['writers','publishers','performers','label'])||count(array_unique($fields))!==count($fields)||!is_array($replacement))vp3_music_catalog_review_error_v1('invalid_request',422,'Choose exact credit fields and one replacement.');
    $fields=array_values(array_intersect(['writers','publishers','performers','label'],$fields));$from=vp3_music_catalog_review_id_v1($input['from_party_id']??null);
    if(($replacement['kind']??null)==='existing'){
        vp3_music_catalog_review_fields_v1($replacement,['kind','party_id']);$replacement=['kind'=>'existing','party_id'=>vp3_music_catalog_review_id_v1($replacement['party_id']??null)];
        if($replacement['party_id']===$from)vp3_music_catalog_review_error_v1('invalid_request',422,'Choose a different replacement party.');
    }elseif(($replacement['kind']??null)==='new'){
        vp3_music_catalog_review_fields_v1($replacement,['kind','name','ipi','pro']);
        try{$party=music_song_metadata_v1_party_candidate($pdo,$workspaceId,['party_id'=>'','name'=>$replacement['name']??null,'ipi'=>$replacement['ipi']??'','pro'=>$replacement['pro']??'','role'=>'']);}catch(RuntimeException){vp3_music_catalog_review_error_v1('invalid_request',422,'Enter valid immutable replacement party details.');}
        if($fields===['label']&&($party['ipi']!==''||$party['pro']!==''))vp3_music_catalog_review_error_v1('invalid_request',422,'Label-only replacement accepts a name. Do not discard IPI or PRO details silently.');
        $replacement=['kind'=>'new','name'=>$party['name'],'ipi'=>$party['ipi'],'pro'=>$party['pro']];
    }else vp3_music_catalog_review_error_v1('invalid_request',422,'Choose an existing party or create immutable replacement details.');
    return ['operation'=>'replace_party','from_party_id'=>$from,'fields'=>$fields,'replacement'=>$replacement];
}
function vp3_music_catalog_review_party_v1(PDO $pdo,int $workspaceId,string $id,bool $lock=false): array
{
    $q=$pdo->prepare('SELECT party_id,name,ipi,pro FROM music_parties_v1 WHERE workspace_id=? AND party_id=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));$q->execute([$workspaceId,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)vp3_music_catalog_review_error_v1('source_unavailable',404,'A reviewed party is unavailable in this workspace.');return $row;
}
function vp3_music_catalog_review_recording_facts_v1(PDO $pdo,int $workspaceId,string $id,bool $lock=false): array
{
    $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT catalog_track_id FROM music_recordings_v1 WHERE workspace_id=? AND recording_id=?'.$suffix);$q->execute([$workspaceId,$id]);$catalogId=(int)$q->fetchColumn();
    $q=$pdo->prepare('SELECT * FROM artist_catalog_tracks_v181 WHERE workspace_id=? AND id=?'.$suffix);$q->execute([$workspaceId,$catalogId]);$catalog=$q->fetch(PDO::FETCH_ASSOC);
    if(!$catalog)vp3_music_catalog_review_error_v1('source_unavailable',404,'A selected recording is unavailable in this workspace.');
    $facts=vp3_music_catalog_review_facts_v1($pdo,$workspaceId,$catalog,$lock);
    if(($facts['recording']['recording_id']??null)!==$id)vp3_music_catalog_review_error_v1('source_unavailable',404,'The selected recording identity changed.');return $facts;
}
function vp3_music_catalog_review_identity_row_v1(array $facts): array
{
    $r=$facts['recording'];$w=$facts['work'];$c=$facts['catalog'];
    return ['catalog_track_id'=>(int)$c['id'],'recording_id'=>$r['recording_id'],'work_id'=>$r['work_id'],'title'=>vp3_music_catalog_review_safe_v1($c['title']),'recording_version'=>vp3_music_catalog_review_safe_v1($facts['metadata']['recording_version']??'',120),'archived'=>$r['archived_at']!==null,'published'=>(int)$c['is_published']===1,'catalog_revision'=>music_catalog_revision($c),'metadata_revision'=>(int)$r['revision'],'work_revision'=>$w?(int)$w['revision']:null,'revision_fingerprint'=>$facts['fingerprint']];
}
/** Replace every matching occurrence, retaining exact list order and role. */
function vp3_music_catalog_review_replace_v1(array $credits,string $source,array $replacement,array $owner,string $field,array &$occurrences,bool &$duplicate): array
{
    $out=[];$seen=[];
    foreach($credits as $position=>$credit){
        $after=$credit;
        if($credit['party_id']===$source){
            $after=$replacement+['role'=>$credit['role']];
            $occurrences[]=['owner'=>$owner,'field'=>$field,'position'=>$position,'role'=>$credit['role'],'before'=>$credit,'after'=>$after];
        }
        $key=($after['party_id']??'new')."|".$after['role'];if(isset($seen[$key]))$duplicate=true;$seen[$key]=true;$out[]=$after;
    }
    return $out;
}
/** Build complete closure and fences under the canonical workspace transaction. */
function vp3_music_catalog_review_plan_v1(PDO $pdo,array $scope,array $selected,array $change,bool $lock=false): array
{
    $workspaceId=$scope['workspace_id'];$source=vp3_music_catalog_review_party_v1($pdo,$workspaceId,$change['from_party_id'],$lock);
    $replacement=$change['replacement'];$target=$replacement['kind']==='existing'?vp3_music_catalog_review_party_v1($pdo,$workspaceId,$replacement['party_id'],$lock):array_diff_key($replacement,['kind'=>true]);
    $display=$replacement['kind']==='new'?['kind'=>'new']+$target:$target;
    $facts=[];$workChanges=[];$recordingChanges=[];$memberships=[];$occurrences=[];$duplicate=false;$blockers=[];$affected=[];
    foreach($selected as $id){$facts[$id]=vp3_music_catalog_review_recording_facts_v1($pdo,$workspaceId,$id,$lock);$item=vp3_music_catalog_review_item_v1($pdo,$workspaceId,$facts[$id],false);$blockers=[...$blockers,...$item['selection_blockers']];}
    foreach($selected as $id){
        $fact=$facts[$id];$m=$fact['metadata'];if($m===null||!$fact['work']||$fact['mapping']||$fact['party_conflict'])continue;$wid=$fact['work']['work_id'];
        foreach($change['fields'] as $field){
            if(in_array($field,['writers','publishers'],true)){
                if(isset($workChanges[$wid]['fields'][$field]))continue;
                if(!array_filter($m[$field],static fn(array $p):bool=>$p['party_id']===$source['party_id']))continue;
                $updated=vp3_music_catalog_review_replace_v1($m[$field],$source['party_id'],$display,['kind'=>'work','id'=>$wid],$field,$occurrences,$duplicate);
                if(!isset($workChanges[$wid]))$workChanges[$wid]=['row'=>$fact['work'],'metadata'=>music_song_metadata_v1_decode($fact['work']['metadata_json']),'fields'=>[]];
                $workChanges[$wid]['metadata'][$field]=$updated;$workChanges[$wid]['fields'][$field]=true;
            }elseif($field==='performers'){
                if(array_filter($m[$field],static fn(array $p):bool=>$p['party_id']===$source['party_id'])){$recordingChanges[$id][$field]=vp3_music_catalog_review_replace_v1($m[$field],$source['party_id'],$display,['kind'=>'recording','id'=>$id],$field,$occurrences,$duplicate);$affected[$id]=true;}
            }elseif(($m['label']['party_id']??null)===$source['party_id']){
                $after=$replacement['kind']==='new'?['kind'=>'new','name'=>$target['name'],'ipi'=>$target['ipi'],'pro'=>$target['pro']]:['party_id'=>$target['party_id'],'name'=>$target['name']];
                $occurrences[]=['owner'=>['kind'=>'recording','id'=>$id],'field'=>'label','position'=>null,'role'=>'','before'=>$m['label'],'after'=>$after];$recordingChanges[$id]['label']=$after;$affected[$id]=true;
            }
        }
    }
    ksort($workChanges,SORT_STRING);$suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    foreach($workChanges as $wid=>$work){
        $q=$pdo->prepare('SELECT recording_id FROM music_recordings_v1 WHERE workspace_id=? AND work_id=? ORDER BY recording_id LIMIT 101'.$suffix);$q->execute([$workspaceId,$wid]);$members=$q->fetchAll(PDO::FETCH_COLUMN);$memberships[$wid]=$members;
        foreach($members as $rid)$affected[$rid]=true;
        if(count($affected)>100)vp3_music_catalog_review_error_v1('impact_too_large',422,'This change affects more than 100 recordings. No subset can be applied.');
    }
    $all=array_unique([...$selected,...array_keys($affected)]);sort($all,SORT_STRING);
    foreach($all as $rid)if(!isset($facts[$rid])){$facts[$rid]=vp3_music_catalog_review_recording_facts_v1($pdo,$workspaceId,$rid,$lock);$item=vp3_music_catalog_review_item_v1($pdo,$workspaceId,$facts[$rid],false);$blockers=[...$blockers,...$item['selection_blockers']];}
    if(count($affected)>100||count($all)>200)vp3_music_catalog_review_error_v1('impact_too_large',422,'This review exceeds the supported complete selection.');
    $affectedIds=array_keys($affected);sort($affectedIds,SORT_STRING);$additional=array_values(array_diff($affectedIds,$selected));
    if(!$affectedIds)$blockers[]='no_matches';if($additional)$blockers[]='selection_incomplete';if($duplicate)$blockers[]='duplicate_credit';$blockers=array_values(array_unique($blockers));
    $records=[];$baselines=[];
    foreach($all as $rid){$records[]=vp3_music_catalog_review_identity_row_v1($facts[$rid])+['selected'=>in_array($rid,$selected,true),'affected'=>isset($affected[$rid])];$baselines[$rid]=vp3_music_catalog_review_fence_v1($facts[$rid]);}
    $works=[];foreach($workChanges as $wid=>$work)$works[]=['work_id'=>$wid,'title'=>vp3_music_catalog_review_safe_v1($work['row']['title']),'revision'=>(int)$work['row']['revision'],'recording_ids'=>$memberships[$wid],'changed_fields'=>array_keys($work['fields'])];
    $state=$blockers?(count($blockers)===1&&$blockers[0]==='selection_incomplete'?'incomplete':'blocked'):'ready';
    return ['public'=>['actor_user_id'=>$scope['owner_user_id'],'workspace'=>$scope['workspace'],'state'=>$state,'selected_recording_ids'=>$selected,'affected_recording_ids'=>$affectedIds,'additional_recording_ids'=>$additional,'records'=>$records,'works'=>$works,'occurrences'=>$occurrences,'can_apply'=>$state==='ready','blocking_reasons'=>$blockers,'conflicts'=>[]],
        'baseline'=>['workspace_owner_user_id'=>(int)$scope['workspace_row']['artist_user_id'],'records'=>$baselines,'memberships'=>$memberships,'source'=>$source,'target'=>$target],
        'change'=>$change,'facts'=>$facts,'work_changes'=>$workChanges,'recording_changes'=>$recordingChanges];
}
function vp3_music_catalog_review_preview_identity_v1(mixed $id,mixed $hash): void
{
    if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))vp3_music_catalog_review_error_v1('invalid_request',422,'Use an exact preview identity and hash.');
}
function vp3_music_catalog_review_preview_v1(PDO $pdo,array $user,int $workspaceId,array $selection,array $change,array $context=[]): array
{
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);$selected=vp3_music_catalog_review_selection_v1($selection);$change=vp3_music_catalog_review_change_v1($pdo,$workspaceId,$change);
    if($pdo->inTransaction())vp3_music_catalog_review_error_v1('request_conflict',409,'Create this preview outside a write transaction.');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return music_catalog_transaction($pdo,$workspaceId,function()use($pdo,$user,$workspaceId,$selected,$change,$context):array{
        $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context,true);$plan=vp3_music_catalog_review_plan_v1($pdo,$scope,$selected,$change,true);$now=time();$id=bin2hex(random_bytes(16));
        $public=['id'=>$id,'created_at'=>$now,'expires_at'=>$now+VP3_MUSIC_CATALOG_REVIEW_TTL_V1]+$plan['public'];
        $stored=['public'=>$public,'baseline'=>$plan['baseline'],'change'=>$change,'context'=>$context];$json=vp3_music_catalog_review_json_v1($stored);
        if(strlen($json)>1048576)vp3_music_catalog_review_error_v1('preview_too_large',422,'This complete preview is too large. Choose fewer independent recordings.');
        $hash=hash('sha256',$json);$scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context,true);
        $pdo->prepare('INSERT INTO music_catalog_review_previews_v1(id,workspace_id,user_id,context_json,preview_json,preview_hash,created_at,expires_at,applied_request_key) VALUES(?,?,?,?,?,?,?,?,NULL)')->execute([$id,$workspaceId,$scope['owner_user_id'],vp3_music_catalog_review_json_v1($context),$json,$hash,$now,$now+VP3_MUSIC_CATALOG_REVIEW_TTL_V1]);
        return vp3_music_catalog_review_response_v1($scope,['preview'=>$public+['hash'=>$hash],'receipt'=>null]);
    });
}

function vp3_music_catalog_review_preview_row_v1(PDO $pdo,array $scope,string $id,string $hash,bool $lock=false): array
{
    vp3_music_catalog_review_preview_identity_v1($id,$hash);
    $q=$pdo->prepare('SELECT * FROM music_catalog_review_previews_v1 WHERE id=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||(int)$row['workspace_id']!==$scope['workspace_id']||(int)$row['user_id']!==$scope['owner_user_id'])vp3_music_catalog_review_error_v1('source_unavailable',404,'This preview is unavailable in the current workspace.');
    if(!hash_equals((string)$row['preview_hash'],$hash)||!hash_equals($hash,hash('sha256',(string)$row['preview_json'])))vp3_music_catalog_review_error_v1('request_conflict',409,'The exact preview could not be verified.');
    if(!hash_equals((string)$row['context_json'],vp3_music_catalog_review_json_v1($scope['context'])))vp3_music_catalog_review_error_v1('permission_denied',403,'This preview belongs to a different request scope.');
    return $row;
}
function vp3_music_catalog_review_conflict_v1(string $code,?array $identity,?string $field,mixed $expected,mixed $current,string $message): array
{return ['code'=>$code,'recording_id'=>$identity['recording_id']??null,'work_id'=>$identity['work_id']??null,'catalog_track_id'=>$identity['catalog_track_id']??null,'field'=>$field,'expected'=>$expected,'current'=>$current,'message'=>$message];}
function vp3_music_catalog_review_conflicts_v1(array $saved,array $current): array
{
    $conflicts=[];
    if($saved['workspace_owner_user_id']!==$current['workspace_owner_user_id'])$conflicts[]=vp3_music_catalog_review_conflict_v1('mapping',null,null,'original_workspace_owner','changed_workspace_owner','Workspace ownership changed.');
    foreach($saved['records'] as $rid=>$before){
        $after=$current['records'][$rid]??null;if(!$after){$conflicts[]=vp3_music_catalog_review_conflict_v1('mapping',$before,null,'available','unavailable','A reviewed recording is unavailable.');continue;}
        foreach(['catalog_revision'=>'catalog_revision','metadata_revision'=>'recording_revision','work_revision'=>'work_revision','metadata_hash'=>'recording_revision','work_hash'=>'work_revision','party_hash'=>'party_details'] as $key=>$code){
            if($before[$key]!==$after[$key])$conflicts[]=vp3_music_catalog_review_conflict_v1($code,$before,null,$before[$key],$after[$key],'The reviewed '.$code.' changed.');
        }
        foreach(['writers','publishers','performers','label'] as $field)if(($before['field_hashes'][$field]??null)!==($after['field_hashes'][$field]??null))$conflicts[]=vp3_music_catalog_review_conflict_v1(in_array($field,['writers','publishers'],true)?'work_revision':'recording_revision',$before,$field,$before['field_hashes'][$field]??null,$after['field_hashes'][$field]??null,'The reviewed '.$field.' changed.');
        $local=['work_id','source_track_id','asset_id','archived_at','mapping','source_hash','album_hash','photo_hash','audio','artwork'];
        foreach($local as $key)if(($before[$key]??null)!==($after[$key]??null)){$conflicts[]=vp3_music_catalog_review_conflict_v1('mapping',$before,null,vp3_music_catalog_review_hash_v1($before[$key]??null),vp3_music_catalog_review_hash_v1($after[$key]??null),'A reviewed mapping, publication or file observation changed.');break;}
    }
    foreach($saved['memberships'] as $wid=>$members)if(($current['memberships'][$wid]??null)!==$members)$conflicts[]=vp3_music_catalog_review_conflict_v1('work_membership',['work_id'=>$wid],null,vp3_music_catalog_review_hash_v1($members),vp3_music_catalog_review_hash_v1($current['memberships'][$wid]??[]),'The complete composition membership changed.');
    foreach(['source','target'] as $which)if(!hash_equals(vp3_music_catalog_review_hash_v1($saved[$which]),vp3_music_catalog_review_hash_v1($current[$which])))$conflicts[]=vp3_music_catalog_review_conflict_v1('party_details',null,null,vp3_music_catalog_review_hash_v1($saved[$which]),vp3_music_catalog_review_hash_v1($current[$which]),'Reviewed immutable party details changed.');
    return array_slice($conflicts,0,200);
}
function vp3_music_catalog_review_current_plan_v1(PDO $pdo,array $scope,array $stored,bool $lock=false): array
{
    // Prove every previously disclosed source still belongs to this current
    // workspace before returning any retained private proposal details.
    $facts=[];foreach($stored['public']['records'] as $record)$facts[$record['recording_id']]=vp3_music_catalog_review_recording_facts_v1($pdo,$scope['workspace_id'],$record['recording_id'],$lock);
    try{return vp3_music_catalog_review_plan_v1($pdo,$scope,$stored['public']['selected_recording_ids'],$stored['change'],$lock);}
    catch(MusicCatalogReviewV1Exception $error){
        if($error->publicCode!=='impact_too_large')throw $error;
        return ['impact_overflow'=>true,'facts'=>$facts];
    }
}
function vp3_music_catalog_review_plan_conflicts_v1(array $baseline,array $plan): array
{
    if(!empty($plan['impact_overflow']))return [vp3_music_catalog_review_conflict_v1('work_membership',null,null,'complete_impact_at_most_100','impact_exceeds_100','The complete shared-work membership grew beyond this preview.')];
    return vp3_music_catalog_review_conflicts_v1($baseline,$plan['baseline']);
}
function vp3_music_catalog_review_read_preview_v1(PDO $pdo,array $user,int $workspaceId,string $previewId,string $previewHash,array $context=[]): array
{
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);$row=vp3_music_catalog_review_preview_row_v1($pdo,$scope,$previewId,$previewHash);$stored=vp3_music_catalog_review_decode_v1($row['preview_json']);$preview=$stored['public']+['hash'=>$previewHash];$receipt=null;
    $current=vp3_music_catalog_review_current_plan_v1($pdo,$scope,$stored);$conflicts=vp3_music_catalog_review_plan_conflicts_v1($stored['baseline'],$current);
    if($row['applied_request_key']!==null){$saved=music_catalog_receipt_read_v1($pdo,$workspaceId,$scope['owner_user_id'],$row['applied_request_key']);if(!$saved||($saved['request_kind']??'')!=='credit_review')vp3_music_catalog_review_error_v1('source_unavailable',404,'The applied review receipt is unavailable.');$receipt=vp3_music_catalog_review_decode_v1($saved['result_json'])['receipt'];$preview['state']='applied';$preview['blocking_reasons']=['preview_applied'];}
    elseif((int)$row['expires_at']<=time()){$preview['state']='expired';$preview['blocking_reasons']=['preview_expired'];}
    elseif($conflicts){$preview['state']='stale';$preview['blocking_reasons']=['preview_stale'];}
    $preview['conflicts']=$conflicts;$preview['can_apply']=$preview['state']==='ready';
    $fences=[];foreach($current['facts'] as $f)$fences[(int)$f['catalog']['id']]=$f['fingerprint'];$scope=vp3_music_catalog_review_final_v1($pdo,$scope,$fences);
    vp3_music_catalog_review_party_v1($pdo,$workspaceId,$stored['change']['from_party_id']);
    if($stored['change']['replacement']['kind']==='existing')vp3_music_catalog_review_party_v1($pdo,$workspaceId,$stored['change']['replacement']['party_id']);
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);
    return vp3_music_catalog_review_response_v1($scope,['preview'=>$preview,'receipt'=>$receipt]);
}
function vp3_music_catalog_review_request_id_v1(string $id): string
{
    if(!preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/iD',$id))vp3_music_catalog_review_error_v1('invalid_request',422,'Use a stable Apply request identifier.');return strtolower($id);
}
function vp3_music_catalog_review_apply_v1(PDO $pdo,array $user,int $workspaceId,string $requestId,string $previewId,string $previewHash,array $selectedRecordingIds,array $context=[]): array
{
    vp3_music_catalog_review_preview_identity_v1($previewId,$previewHash);$requestId=vp3_music_catalog_review_request_id_v1($requestId);$selected=vp3_music_catalog_review_selection_v1(['recording_ids'=>$selectedRecordingIds]);
    vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$context);
    return music_catalog_credit_apply_v1($pdo,$workspaceId,$user,['preview_id'=>$previewId,'preview_hash'=>$previewHash,'selected_recording_ids'=>$selected,'context'=>$context],$requestId);
}
function vp3_music_catalog_review_receipt_projection_v1(PDO $pdo,array $scope,array $result,bool $lock=false): array
{
    $items=[];$changed=false;
    if((int)($result['workspace_owner_user_id']??0)!==(int)$scope['workspace_row']['artist_user_id'])vp3_music_catalog_review_error_v1('source_unavailable',404,'Workspace ownership changed since this receipt.');
    foreach($result['receipt']['recordings'] as $record){$facts=vp3_music_catalog_review_recording_facts_v1($pdo,$scope['workspace_id'],$record['recording_id'],$lock);$item=vp3_music_catalog_review_identity_row_v1($facts);$items[]=$item;if($item['metadata_revision']!==$record['after_revision']||!hash_equals($result['after_fingerprints'][$record['recording_id']]??'', $facts['fingerprint']))$changed=true;}
    vp3_music_catalog_review_scope_v1($pdo,$scope['user'],$scope['workspace_id'],$scope['context'],$lock);
    return ['changed_since_apply'=>$changed,'items'=>$items];
}
/** Internal locked implementation of the canonical catalog entry point. */
function vp3_music_catalog_review_apply_locked_v1(PDO $pdo,array $user,int $workspaceId,string $requestKey,array $input): array
{
    music_song_metadata_v1_require_transaction($pdo);$scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$input['context'],true);
    $identity=['operation'=>'credit_review_v1','actor'=>$scope['owner_user_id'],'workspace'=>$workspaceId,'context'=>$scope['context'],'preview_id'=>$input['preview_id'],'preview_hash'=>$input['preview_hash'],'selected_recording_ids'=>$input['selected_recording_ids']];$requestHash=vp3_music_catalog_review_hash_v1($identity);
    $saved=music_catalog_receipt_read_v1($pdo,$workspaceId,$scope['owner_user_id'],$requestKey,true);
    if($saved){
        if(($saved['request_kind']??'catalog')!=='credit_review'||!hash_equals($saved['payload_hash'],$requestHash))vp3_music_catalog_review_error_v1('request_conflict',409,'This Apply request already belongs to different content.');
        $result=vp3_music_catalog_review_decode_v1($saved['result_json']);$current=vp3_music_catalog_review_receipt_projection_v1($pdo,$scope,$result,true);
        return vp3_music_catalog_review_response_v1($scope,['replayed'=>true,'receipt'=>$result['receipt'],'current'=>$current]);
    }
    $row=vp3_music_catalog_review_preview_row_v1($pdo,$scope,$input['preview_id'],$input['preview_hash'],true);$stored=vp3_music_catalog_review_decode_v1($row['preview_json']);
    if($stored['public']['selected_recording_ids']!==$input['selected_recording_ids'])vp3_music_catalog_review_error_v1('request_conflict',409,'The exact selected recordings must match this preview.');
    if($row['applied_request_key']!==null)vp3_music_catalog_review_error_v1('preview_applied',409,'This preview was already applied. Use its original receipt or create a new preview.');
    if((int)$row['expires_at']<=time())vp3_music_catalog_review_error_v1('preview_expired',409,'This preview expired. Create a new preview before applying.');
    $plan=vp3_music_catalog_review_current_plan_v1($pdo,$scope,$stored,true);$conflicts=vp3_music_catalog_review_plan_conflicts_v1($stored['baseline'],$plan);
    if($conflicts)vp3_music_catalog_review_error_v1('preview_stale',409,'The catalog changed after this preview. No credit was changed.',$conflicts);
    if(!$stored['public']['can_apply']||!$plan['public']['can_apply']){
        $reasons=$plan['public']['blocking_reasons'];$code=in_array('selection_incomplete',$reasons,true)?'selection_incomplete':(in_array('duplicate_credit',$reasons,true)?'duplicate_credit':'request_conflict');
        vp3_music_catalog_review_error_v1($code,409,'Resolve the preview blockers and create a new complete preview. No credit was changed.');
    }
    $replacement=$stored['change']['replacement'];
    if($replacement['kind']==='existing')$party=vp3_music_catalog_review_party_v1($pdo,$workspaceId,$replacement['party_id'],true);
    else{$candidate=array_diff_key($replacement,['kind'=>true]);$party=music_song_metadata_v1_party($pdo,$workspaceId,$scope['owner_user_id'],['party_id'=>'']+$candidate+['role'=>'']);unset($party['role']);}
    $materialize=static function(array $credits)use($party):array{foreach($credits as &$credit)if(($credit['kind']??null)==='new'){$role=$credit['role']??'';$credit=$party+['role'=>$role];}unset($credit);return $credits;};
    $workReceipts=[];$updatedWorks=[];
    foreach($plan['work_changes'] as $wid=>$change){
        $metadata=$change['metadata'];foreach(['writers','publishers'] as $field)$metadata[$field]=$materialize($metadata[$field]);
        $old=$change['row'];$updated=music_song_metadata_v1_update_work_locked($pdo,$old,$metadata,(int)$old['revision'],$scope['owner_user_id'],'reviewed_credit');$updatedWorks[$wid]=$updated;
        $workReceipts[]=['work_id'=>$wid,'before_revision'=>(int)$old['revision'],'after_revision'=>(int)$updated['revision']];
    }
    $recordingReceipts=[];
    foreach($plan['public']['affected_recording_ids'] as $rid){
        $facts=$plan['facts'][$rid];$old=$facts['recording'];$metadata=$facts['metadata'];$wid=$old['work_id'];$work=$updatedWorks[$wid]??$facts['work'];
        $metadata=array_replace($metadata,music_song_metadata_v1_decode($work['metadata_json']),['work_id'=>$wid,'work_revision'=>(int)$work['revision']]);
        foreach($plan['recording_changes'][$rid]??[] as $field=>$credits){
            if($field==='label')$metadata[$field]=['party_id'=>$party['party_id'],'name'=>$party['name']];else $metadata[$field]=$materialize($credits);
        }
        $updated=music_song_metadata_v1_update_recording_metadata_locked($pdo,$old,$facts['catalog'],$metadata,(int)$old['revision'],$scope['owner_user_id'],'reviewed_credit','replace_party');
        $recordingReceipts[]=['recording_id'=>$rid,'catalog_track_id'=>(int)$old['catalog_track_id'],'before_revision'=>(int)$old['revision'],'after_revision'=>(int)$updated['revision']];
    }
    $receipt=['request_id'=>$requestKey,'preview_id'=>$row['id'],'preview_hash'=>$row['preview_hash'],'applied_at'=>time(),'replacement_party_id'=>$party['party_id'],'works'=>$workReceipts,'recordings'=>$recordingReceipts];$after=[];
    foreach($recordingReceipts as $record)$after[$record['recording_id']]=vp3_music_catalog_review_recording_facts_v1($pdo,$workspaceId,$record['recording_id'],true)['fingerprint'];
    $result=['receipt'=>$receipt,'workspace_owner_user_id'=>(int)$scope['workspace_row']['artist_user_id'],'after_fingerprints'=>$after];
    music_catalog_receipt_write_v1($pdo,$workspaceId,$scope['owner_user_id'],$requestKey,$requestHash,'credit_review',null,$result);
    $q=$pdo->prepare('UPDATE music_catalog_review_previews_v1 SET applied_request_key=? WHERE id=? AND applied_request_key IS NULL');$q->execute([$requestKey,$row['id']]);if($q->rowCount()!==1)vp3_music_catalog_review_error_v1('preview_applied',409,'This preview was already applied.');
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,$workspaceId,$scope['context'],true);$current=vp3_music_catalog_review_receipt_projection_v1($pdo,$scope,$result,true);
    return vp3_music_catalog_review_response_v1($scope,['replayed'=>false,'receipt'=>$receipt,'current'=>$current]);
}
