<?php
declare(strict_types=1);

require_once __DIR__.'/music-song-metadata-v1.php';
require_once __DIR__.'/music-workspace-resources-v330.php';
require_once __DIR__.'/artist-music-v185.php';
require_once __DIR__.'/artist-media-v182.php';

const MUSIC_CATALOG_REVIEW_PROTOCOL_V1='vp3_music_catalog_review_v1';

final class MusicCatalogReviewUpgradeRequiredV1 extends RuntimeException
{
    public function __construct(){parent::__construct('Run Database Upgrade to enable catalog review.',503);}
}

function music_catalog_review_schema_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install catalog review outside a transaction.',409);
    $text=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'LONGTEXT':'TEXT';
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_catalog_review_plans_v1 (
        id CHAR(32) NOT NULL PRIMARY KEY,workspace_id BIGINT NOT NULL,user_id BIGINT NOT NULL,
        request_key CHAR(64) NOT NULL,request_hash CHAR(64) NOT NULL,request_json {$text} NOT NULL,
        plan_json {$text} NOT NULL,plan_hash CHAR(64) NOT NULL,created_at DATETIME NOT NULL,expires_at BIGINT NOT NULL,
        committed_at DATETIME NULL,receipt_json {$text} NULL,UNIQUE(workspace_id,user_id,request_key)
    ){$tail}");
}

function music_catalog_review_ready_v1(PDO $pdo): bool
{
    if(!music_song_metadata_v1_schema_ready($pdo))return false;
    try{$pdo->query('SELECT id,workspace_id,user_id,request_key,request_hash,request_json,plan_json,plan_hash,created_at,expires_at,committed_at,receipt_json FROM music_catalog_review_plans_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function music_catalog_review_fields_v1(array $input,array $allowed): void
{if(array_diff(array_keys($input),$allowed))throw new RuntimeException('Unsupported catalog review field.',422);}

function music_catalog_review_encode_v1(mixed $value): string
{
    $sort=static function(mixed $value)use(&$sort):mixed{if(!is_array($value))return $value;if(!array_is_list($value))ksort($value,SORT_STRING);return array_map($sort,$value);};
    return json_encode($sort($value),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
}

function music_catalog_review_decode_v1(string $raw): array
{
    if(strlen($raw)>1048576)throw new RuntimeException('This saved review exceeds its supported size.',409);
    try{$value=json_decode($raw,true,48,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('This saved review is unavailable.',409);}
    if(!is_array($value)||array_is_list($value))throw new RuntimeException('This saved review is unavailable.',409);return $value;
}

function music_catalog_review_scope_v1(PDO $pdo,array $user,int $workspaceId,bool $lock=false): array
{
    $owner=(int)($user['id']??0);
    if($owner<1||$workspaceId<1||$workspaceId>2147483647||(function_exists('db')&&db()!==$pdo))throw new RuntimeException('Choose your authorized Music Workspace.',403);
    if(function_exists('current_user')){$viewer=current_user();if(!$viewer||(int)$viewer['id']!==$owner)throw new RuntimeException('Your signed-in account changed.',403);}
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Catalog review requires the signed-in workspace manager.',403);
    $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1'.$suffix);$q->execute([$owner]);$live=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT * FROM artist_workspaces_v181 WHERE id=?'.$suffix);$q->execute([$workspaceId]);$workspace=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||!function_exists('has_permission')||!has_permission('account.access',$live))throw new RuntimeException('Account access is unavailable.',403);
    if(!$workspace||!music_workspace_resources_v330_workspace_enabled($pdo,$workspaceId))throw new RuntimeException('This Music Workspace is unavailable with current access.',403);
    if($lock){
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.$suffix);$q->execute([(int)$workspace['artist_user_id']]);if(!$q->fetchColumn())throw new RuntimeException('Workspace owner access changed.',403);
        $q=$pdo->prepare('SELECT team_role FROM artist_team_members WHERE artist_user_id=? AND member_user_id=?'.$suffix);$q->execute([(int)$workspace['artist_user_id'],$owner]);$q->fetchAll();
    }
    music_song_metadata_v1_require_manager($pdo,$workspaceId,$live);
    if(!music_catalog_review_ready_v1($pdo))throw new MusicCatalogReviewUpgradeRequiredV1();
    return ['user'=>$live,'owner_user_id'=>$owner,'workspace'=>['id'=>$workspaceId,'name'=>music_song_metadata_v1_text((string)$workspace['workspace_name'],190,'Workspace name')]];
}

function music_catalog_review_response_v1(array $scope,array $body): array
{return ['ok'=>true,'protocol'=>MUSIC_CATALOG_REVIEW_PROTOCOL_V1,'owner_user_id'=>$scope['owner_user_id'],'workspace'=>$scope['workspace']]+$body;}

/** Keep the canonical workspace/plan/metadata locks while letting the final
 * guard observe separately committed role, plugin and entitlement changes.
 * SET TRANSACTION affects this transaction only, never other catalog writers or
 * the connection's default isolation. Callers must own the entire transaction. */
function music_catalog_review_transaction_v1(PDO $pdo,int $workspaceId,callable $write): mixed
{
    if($pdo->inTransaction())throw new RuntimeException('Open a review outside an existing transaction.',409);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return music_catalog_transaction($pdo,$workspaceId,$write);
}

function music_catalog_review_ids_v1(mixed $ids): array
{
    if(!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>50)throw new RuntimeException('Select between 1 and 50 songs.',422);
    foreach($ids as $id)if(!is_int($id)||$id<1||$id>2147483647)throw new RuntimeException('Choose valid catalog song identifiers.',422);
    if(count(array_unique($ids))!==count($ids))throw new RuntimeException('Select each song only once.',422);sort($ids,SORT_NUMERIC);return $ids;
}

function music_catalog_review_filters_v1(array $input): array
{
    music_catalog_review_fields_v1($input,['query','issue','state','after']);
    $query=music_song_metadata_v1_text($input['query']??'',190,'Search');$issue=$input['issue']??'all';$state=$input['state']??'active';$after=$input['after']??0;
    if(!in_array($issue,['all','credits','identifiers','artwork','audio','mapping'],true)||!in_array($state,['active','archived','all'],true)||!is_int($after)||$after<0||$after>2147483647)
        throw new RuntimeException('Choose supported catalog review filters.',422);
    return ['query'=>$query,'issue'=>$issue,'state'=>$state,'after'=>$after];
}

function music_catalog_review_editor_v1(int $workspaceId,int $catalogId,string $field='',bool $archived=false,array $filters=[]): string
{
    $fields=['writers','publishers','performers','label','isrc','iswc','ipi','pro','writers_ipi','writers_pro','publishers_ipi','publishers_pro','artwork','audio','mapping','title'];
    if($field!==''&&!in_array($field,$fields,true))throw new LogicException('Invalid review destination field.');
    if($field==='audio')$path='/music-file-repair.php?'.http_build_query(['workspace'=>$workspaceId,'kind'=>'catalog','id'=>$catalogId]).'#replace-audio';
    else{
        $query=['workspace'=>$workspaceId,'tab'=>'tracks','edit'=>$catalogId];if($archived)$query['archived']=1;if($field!=='')$query['review_field']=$field;$query['review_return']=1;
        foreach(['query'=>'review_q','issue'=>'review_issue','state'=>'review_state','after'=>'review_after'] as $key=>$name)if(array_key_exists($key,$filters))$query[$name]=$filters[$key];
        $path='/music-library.php?'.http_build_query($query,'','&',PHP_QUERY_RFC3986).'#editor';
    }
    return function_exists('url')?url($path):$path;
}

/** Internal data only; private fields never leave this boundary. */
function music_catalog_review_facts_v1(PDO $pdo,int $workspaceId,array $catalog,bool $lock=false): array
{
    $recording=music_song_metadata_v1_row($pdo,$workspaceId,(int)$catalog['id'],$lock);$work=null;$metadata=null;$readiness=null;$invalid=false;
    $mapping=music_song_metadata_v1_mapping_issue($pdo,$catalog);
    if($recording){
        if((int)($recording['source_track_id']??0)!==(int)($catalog['source_track_id']??0))$mapping='recording_backing_conflict';
        $work=music_song_metadata_v1_work_row($pdo,$workspaceId,$recording['work_id'],$lock);
        try{
            if(!$work)throw new RuntimeException('Composition is unavailable.',409);
            $metadata=array_replace(music_song_metadata_v1_decode($recording['metadata_json']),music_song_metadata_v1_decode($work['metadata_json']),['work_id'=>$work['work_id'],'work_revision'=>(int)$work['revision']]);
            foreach(['writers','publishers','performers'] as $group)if(!is_array($metadata[$group]??null)||!array_is_list($metadata[$group])||count($metadata[$group])>50)throw new RuntimeException('Credits are unavailable.',409);
            $envelope=music_song_metadata_v1_envelope($pdo,$recording,$catalog);$readiness=array_intersect_key($envelope['readiness'],['catalog'=>true,'playback'=>true]);
        }catch(JsonException|RuntimeException $error){if($error instanceof PDOException)throw $error;$metadata=null;$invalid=true;}
    }
    return ['catalog'=>$catalog,'recording'=>$recording,'work'=>$work,'metadata'=>$metadata,'readiness'=>$readiness,'invalid'=>$invalid,'mapping'=>$mapping];
}

function music_catalog_review_credit_v1(array $credit): array
{
    $out=[];foreach(['party_id'=>36,'name'=>190,'ipi'=>32,'pro'=>120,'role'=>100] as $key=>$max)$out[$key]=music_song_metadata_v1_text($credit[$key]??'', $max,'Credit '.$key);
    $out['party_id']=music_song_metadata_v1_id($out['party_id'],'saved credit',false);if($out['name']==='')throw new RuntimeException('The saved credit name is unavailable.',409);
    return $out;
}

function music_catalog_review_item_v1(PDO $pdo,int $workspaceId,array $facts,array $filters=[]): array
{
    $catalog=$facts['catalog'];$recording=$facts['recording'];$work=$facts['work'];$metadata=$facts['metadata'];$id=(int)$catalog['id'];$archived=$recording&&$recording['archived_at']!==null;
    $findings=[];$add=static function(string $code,string $category,string $label,string $detail,string $field)use(&$findings,$workspaceId,$id,$archived,$filters):void{
        $findings[]=['code'=>$code,'category'=>$category,'label'=>$label,'detail'=>$detail,'field'=>$field,'url'=>music_catalog_review_editor_v1($workspaceId,$id,$field,$archived,$filters)];
    };
    $credits=['writers'=>[],'publishers'=>[],'performers'=>[]];
    if(!$recording)$add('metadata_missing','mapping','Create song metadata','This catalog song has no saved recording metadata. Open its editor to review the identity.','mapping');
    elseif($facts['invalid'])$add('metadata_unavailable','mapping','Review saved metadata','The recording or composition metadata cannot currently be read.','mapping');
    if($facts['mapping']!==null)$add('mapping_unavailable','mapping','Review Player mapping','The catalog and Player recording do not have a consistent current mapping.','mapping');
    if(trim((string)$catalog['title'])==='')$add('title_missing','mapping','Add a song title','No recording title is saved.','title');
    if($metadata!==null){
        foreach($credits as $group=>$_){
            try{foreach($metadata[$group] as $credit){if(!is_array($credit))throw new RuntimeException('Credit unavailable.',409);$credits[$group][]=music_catalog_review_credit_v1($credit);}}
            catch(RuntimeException){$credits[$group]=[];$add($group.'_unavailable','mapping','Review saved '.$group,'The saved credit list needs an identity review.',$group);continue;}
            if(!$credits[$group])$add($group.'_missing','credits','Add '.($group==='writers'?'writer':($group==='publishers'?'publisher':'performer')).' credits','No '.$group.' are saved. Credits describe the song; they do not establish payment or clearance.',$group);
            elseif($group!=='performers')foreach(['ipi'=>'IPI / CAE','pro'=>'PRO / collecting society'] as $field=>$label){
                if(array_filter($credits[$group],static fn(array $row):bool=>$row[$field]===''))$add($group.'_'.$field.'_unknown','credits','Review '.$label,'Some '.$group.' have no '.$label.' recorded. Leave it unknown when it is not known.',$group.'_'.$field);
            }
        }
        if(trim((string)($metadata['label']['name']??''))==='')$add('label_missing','credits','Review label credit','No label is saved; independent or unassigned label status is not inferred.','label');
        foreach(['isrc'=>'ISRC','iswc'=>'ISWC'] as $key=>$label){
            $status=$metadata[$key.'_status']??'unknown';$value=$metadata[$key]??'';
            try{music_song_metadata_v1_identifier($value,$status,$label);$valid=true;}catch(RuntimeException){$valid=false;}
            if(!$valid)$add($key.'_invalid','identifiers','Review '.$label.' format','The saved identifier and its status are inconsistent. Format checks do not establish registration.',$key);
            elseif($status!=='provided')$add($key.'_'.$status,'identifiers',$label.' '.($status==='unassigned'?'not assigned':'unknown'),$status==='unassigned'?'This identifier is explicitly marked not assigned.':'This identifier is not known or has not been entered.',$key);
        }
    }
    $audio=(string)($catalog['audio_path']??'');$audioFile=artist_music_v185_resolve_audio($pdo,$catalog);
    if($audio==='')$add('audio_missing','audio','Add listening audio','No listening audio is assigned to this song.','audio');
    elseif(!$audioFile||!is_file($audioFile)||!is_readable($audioFile)||filesize($audioFile)<1)$add('audio_unavailable','audio','Repair listening audio','The assigned listening file is missing or unreadable.','audio');
    $albumId=(int)($catalog['album_id']??0);$album=$albumId>0?artist_music_v185_album($pdo,$workspaceId,$albumId):null;
    $photoId=(int)($catalog['cover_photo_id']??0);if($photoId<1&&$album)$photoId=(int)($album['cover_photo_id']??0);
    $photo=$photoId>0?artist_media_v182_resolve_photo_file($pdo,$workspaceId,$photoId):null;
    if($photoId<1)$add(trim((string)($catalog['cover_path']??''))===''?'artwork_missing':'artwork_unavailable','artwork','Review artwork',trim((string)($catalog['cover_path']??''))===''?'No song or album artwork is selected.':'A legacy artwork reference needs a current Media Library selection.','artwork');
    elseif(!$photo||!is_file($photo)||!is_readable($photo)||filesize($photo)<1)$add('artwork_unavailable','artwork','Repair artwork','The selected song or album artwork is missing or unreadable.','artwork');
    if($albumId>0&&!$album)$add('album_mapping_unavailable','mapping','Review album selection','The selected album is unavailable in this workspace.','mapping');
    $state=$archived?'archived':(($facts['mapping']!==null||$facts['invalid']||!$recording)?'unavailable':((int)$catalog['is_published']===1?'published':'draft'));
    $readiness=$facts['readiness']??['catalog'=>['state'=>'unavailable','ready'=>false,'reasons'=>['Review the saved recording metadata.']],
        'playback'=>['state'=>'unknown','ready'=>false,'reasons'=>['Playback readiness is unavailable until the recording metadata can be read.']]];
    return ['catalog_track_id'=>$id,'recording_id'=>$recording['recording_id']??null,'work_id'=>$recording['work_id']??null,
        'revision'=>music_catalog_revision($catalog),'metadata_revision'=>(int)($recording['revision']??0),'work_revision'=>(int)($work['revision']??0),
        'title'=>music_song_metadata_v1_text((string)$catalog['title'],190,'Song title'),'album'=>['id'=>$albumId?:null,'title'=>(string)($album['title']??'')],
        'state'=>$state,'readiness'=>$readiness,'findings'=>$findings,'credits'=>$credits,'editor_url'=>music_catalog_review_editor_v1($workspaceId,$id,'',$archived,$filters)];
}

/** Recheck only the rows actually disclosed, after the bounded collection is
 * complete. A changed source or projection asks for a fresh read; it is not an
 * account-denial claim and does not rescan the catalog or alter saved receipts. */
function music_catalog_review_current_items_v1(PDO $pdo,int $workspaceId,array $collected,array $filters=[]): void
{
    clearstatcache(true);
    foreach($collected as $read){
        $catalog=music_song_metadata_v1_catalog($pdo,$workspaceId,(int)$read['facts']['catalog']['id']);
        if(!$catalog)throw new RuntimeException('A catalog source changed while this review was read. Refresh the review.',409);
        $facts=music_catalog_review_facts_v1($pdo,$workspaceId,$catalog);
        if(music_catalog_review_encode_v1(music_catalog_review_fence_v1($facts))!==music_catalog_review_encode_v1(music_catalog_review_fence_v1($read['facts']))
            ||music_catalog_review_encode_v1(music_catalog_review_item_v1($pdo,$workspaceId,$facts,$filters))!==music_catalog_review_encode_v1($read['item']))
            throw new RuntimeException('A catalog source changed while this review was read. Refresh the review.',409);
    }
}

function music_catalog_review_list_v1(PDO $pdo,array $user,int $workspaceId,array $input=[]): array
{
    if($pdo->inTransaction())throw new RuntimeException('Open catalog review outside an existing transaction.',409);
    $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);$filters=music_catalog_review_filters_v1($input);
    $where='t.workspace_id=? AND t.id>?';$args=[$workspaceId,$filters['after']];
    if($filters['state']!=='all')$where.=$filters['state']==='active'?' AND r.archived_at IS NULL':' AND r.archived_at IS NOT NULL';
    if($filters['query']!==''){$needle='%'.str_replace(['!','%','_'],['!!','!%','!_'],$filters['query']).'%';$where.=" AND (t.title LIKE ? ESCAPE '!' OR t.album LIKE ? ESCAPE '!')";$args[]=$needle;$args[]=$needle;}
    $q=$pdo->prepare('SELECT t.* FROM artist_catalog_tracks_v181 t LEFT JOIN music_recordings_v1 r ON r.workspace_id=t.workspace_id AND r.catalog_track_id=t.id WHERE '.$where.' ORDER BY t.id LIMIT 401');$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $items=[];$collected=[];$scanned=0;$last=$filters['after'];
    foreach($rows as $catalog){if($scanned>=400||count($items)>=25)break;++$scanned;$last=(int)$catalog['id'];$facts=music_catalog_review_facts_v1($pdo,$workspaceId,$catalog);$item=music_catalog_review_item_v1($pdo,$workspaceId,$facts,$filters);
        if($filters['issue']==='all'||in_array($filters['issue'],array_column($item['findings'],'category'),true)){$items[]=$item;$collected[]=['facts'=>$facts,'item'=>$item];}}
    $more=$scanned<count($rows);music_catalog_review_current_items_v1($pdo,$workspaceId,$collected,$filters);$scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);
    return music_catalog_review_response_v1($scope,['filters'=>$filters,'items'=>$items,'pagination'=>['next_after'=>$more?$last:null,'has_more'=>$more,'scanned'=>$scanned,'returned'=>count($items)]]);
}

function music_catalog_review_parties_v1(PDO $pdo,array $user,int $workspaceId,array $input=[]): array
{
    if($pdo->inTransaction())throw new RuntimeException('Open party search outside an existing transaction.',409);
    $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);music_catalog_review_fields_v1($input,['query','after']);
    $query=music_song_metadata_v1_text($input['query']??'',190,'Party search');$after=$input['after']??'';$where='workspace_id=?';$args=[$workspaceId];
    if(!is_string($after)||strlen($after)>512)throw new RuntimeException('Use the returned party cursor.',422);
    if($after!==''){
        $decoded=base64_decode(strtr($after,'-_','+/'),true);
        try{$cursor=is_string($decoded)?json_decode($decoded,true,4,JSON_THROW_ON_ERROR):null;}catch(JsonException){$cursor=null;}
        if(!is_array($cursor)||array_keys($cursor)!==['name','party_id']||!is_string($cursor['name'])||mb_strlen($cursor['name'])>190)throw new RuntimeException('Use the returned party cursor.',422);
        $id=music_song_metadata_v1_id($cursor['party_id'],'party cursor',false);$where.=' AND (name>? OR (name=? AND party_id>?))';$args[]=$cursor['name'];$args[]=$cursor['name'];$args[]=$id;
    }
    if($query!==''){$needle='%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%';$where.=" AND (name LIKE ? ESCAPE '!' OR ipi LIKE ? ESCAPE '!' OR pro LIKE ? ESCAPE '!')";array_push($args,$needle,$needle,$needle);}
    $q=$pdo->prepare('SELECT party_id,name,ipi,pro FROM music_parties_v1 WHERE '.$where.' ORDER BY name,party_id LIMIT 26');$q->execute($args);$items=$q->fetchAll(PDO::FETCH_ASSOC);$more=count($items)>25;$items=array_slice($items,0,25);$next=null;
    if($more){$last=$items[count($items)-1];$next=rtrim(strtr(base64_encode(json_encode(['name'=>$last['name'],'party_id'=>$last['party_id']],JSON_THROW_ON_ERROR)),'+/','-_'),'=');}
    foreach($items as $item){
        $current=music_catalog_review_party_v1($pdo,$workspaceId,$item['party_id']);
        if(music_catalog_review_encode_v1($current)!==music_catalog_review_encode_v1($item))throw new RuntimeException('A contributor changed while this search was read. Search again.',409);
    }
    $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);return music_catalog_review_response_v1($scope,['items'=>$items,'pagination'=>['next_after'=>$next,'has_more'=>$more,'returned'=>count($items)]]);
}

function music_catalog_review_request_v1(array $input): array
{
    music_catalog_review_fields_v1($input,['request_id','catalog_track_ids','change']);
    $request=$input['request_id']??null;
    if(!is_string($request)||!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD',$request))throw new RuntimeException('Use a stable preview request identifier.',422);
    $ids=music_catalog_review_ids_v1($input['catalog_track_ids']??null);$change=$input['change']??null;
    if(!is_array($change)||array_is_list($change))throw new RuntimeException('Choose a reviewed contributor replacement.',422);
    music_catalog_review_fields_v1($change,['kind','group','source','target']);
    if(($change['kind']??null)!=='replace_party'||!in_array($change['group']??null,['writers','publishers','performers'],true)||!is_array($change['source']??null)||!is_array($change['target']??null))throw new RuntimeException('Choose one supported contributor group and replacement.',422);
    music_catalog_review_fields_v1($change['source'],['party_id','role']);$source=['party_id'=>music_song_metadata_v1_id($change['source']['party_id']??null,'source party',false),
        'role'=>music_song_metadata_v1_text($change['source']['role']??null,100,'Source contribution role')];
    $target=$change['target'];
    if(($target['kind']??null)==='existing'){music_catalog_review_fields_v1($target,['kind','party_id']);$target=['kind'=>'existing','party_id'=>music_song_metadata_v1_id($target['party_id']??null,'replacement party',false)];}
    elseif(($target['kind']??null)==='new'){
        music_catalog_review_fields_v1($target,['kind','name','ipi','pro']);$target=['kind'=>'new','name'=>music_song_metadata_v1_text($target['name']??null,190,'Replacement name'),
            'ipi'=>music_song_metadata_v1_text($target['ipi']??'',32,'Replacement IPI / CAE'),'pro'=>music_song_metadata_v1_text($target['pro']??'',120,'Replacement PRO')];
        if($target['name']==='')throw new RuntimeException('Enter a name for the new party.',422);
    }else throw new RuntimeException('Choose an existing party or new immutable party details.',422);
    return ['request_id'=>strtolower($request),'catalog_track_ids'=>$ids,'change'=>['kind'=>'replace_party','group'=>$change['group'],'source'=>$source,'target'=>$target]];
}

function music_catalog_review_party_v1(PDO $pdo,int $workspaceId,string $id,bool $lock=false): array
{
    $q=$pdo->prepare('SELECT party_id,name,ipi,pro FROM music_parties_v1 WHERE workspace_id=? AND party_id=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));$q->execute([$workspaceId,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('Choose a party currently available in this Music Workspace.',404);return $row;
}

function music_catalog_review_fence_v1(array $facts): array
{
    $row=$facts['recording'];$work=$facts['work'];
    return ['catalog_track_id'=>(int)$facts['catalog']['id'],'revision'=>music_catalog_revision($facts['catalog']),
        'recording_id'=>$row['recording_id']??null,'metadata_revision'=>(int)($row['revision']??0),'metadata_hash'=>$row?hash('sha256',$row['metadata_json']):null,
        'work_id'=>$row['work_id']??null,'work_revision'=>(int)($work['revision']??0),'work_hash'=>$work?hash('sha256',$work['metadata_json']):null,
        'asset_id'=>$row['current_asset_id']??null,'source_track_id'=>($row['source_track_id']??null)===null?null:(int)$row['source_track_id']];
}

function music_catalog_review_blocker_v1(string $code,string $message,array $ids=[],?string $work=null): array
{return ['code'=>$code,'message'=>$message,'catalog_track_ids'=>array_values($ids),'work_id'=>$work];}

/** Build only reviewed facts and revision hashes; never copy private notes into a plan. */
function music_catalog_review_build_v1(PDO $pdo,array $scope,array $request,string $id,int $expires): array
{
    $workspaceId=$scope['workspace']['id'];$change=$request['change'];$source=music_catalog_review_party_v1($pdo,$workspaceId,$change['source']['party_id'],true)+['role'=>$change['source']['role']];
    $target=$change['target']['kind']==='existing'?['kind'=>'existing']+music_catalog_review_party_v1($pdo,$workspaceId,$change['target']['party_id'],true):$change['target']+['party_id'=>null];
    $change['source']=$source;$change['target']=$target;$group=$change['group'];$selected=[];$changed=[];$unchanged=[];$fences=[];$factsById=[];$blockers=[];$changedWorks=[];
    $ids=$request['catalog_track_ids'];$lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT * FROM artist_catalog_tracks_v181 WHERE workspace_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY id'.$lock);$q->execute([$workspaceId,...$ids]);$catalogs=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($catalogs)!==count($ids))throw new RuntimeException('One or more selected songs are unavailable in this Music Workspace.',404);
    foreach($catalogs as $catalog){
        $cid=(int)$catalog['id'];$facts=music_catalog_review_facts_v1($pdo,$workspaceId,$catalog,true);$factsById[$cid]=$facts;$fence=music_catalog_review_fence_v1($facts);$fences[]=$fence;
        $item=music_catalog_review_item_v1($pdo,$workspaceId,$facts);$recording=$facts['recording'];$work=$facts['work'];$before=null;$after=null;$hasChange=false;
        if(!$recording||!$work||$facts['invalid'])$blockers[]=music_catalog_review_blocker_v1('metadata_missing','Open this song and review its recording/composition metadata before a batch change.',[$cid]);
        elseif($facts['mapping']!==null)$blockers[]=music_catalog_review_blocker_v1('mapping_unavailable','Review this song’s catalog and Player mapping before a batch change.',[$cid],$work['work_id']);
        else{
            try{
                $result=music_song_metadata_v1_reviewed_credit_list($facts['metadata'][$group],$source,$target);$before=$result['before'];$after=$result['after'];$hasChange=$result['changed'];
                if($before!==null&&music_catalog_review_encode_v1(array_intersect_key($before,array_flip(['party_id','name','ipi','pro'])))!==music_catalog_review_encode_v1(array_intersect_key($source,array_flip(['party_id','name','ipi','pro']))))
                    $blockers[]=music_catalog_review_blocker_v1('mapping_unavailable','The saved source credit no longer matches its immutable party facts. Review the song first.',[$cid],$work['work_id']);
            }catch(RuntimeException $error){$blockers[]=music_catalog_review_blocker_v1('duplicate_credit',$error->getMessage(),[$cid],$work['work_id']);}
            if($recording['archived_at']!==null)$blockers[]=music_catalog_review_blocker_v1('archived_recording','Restore this archived song before changing its credits.',[$cid],$work['work_id']);
            if($hasChange&&$group!=='performers')$changedWorks[$work['work_id']]=$work;
        }
        if($hasChange)$changed[]=$cid;else $unchanged[]=$cid;
        $selected[]=array_intersect_key($item,array_flip(['catalog_track_id','recording_id','work_id','title','revision','metadata_revision','work_revision','state','editor_url']))
            +['changed'=>$hasChange,'before'=>$before,'after'=>$after];
    }
    if($target['kind']==='new'&&array_intersect_key($source,array_flip(['name','ipi','pro']))===array_intersect_key($target,array_flip(['name','ipi','pro'])))
        $blockers[]=music_catalog_review_blocker_v1('no_changes','The new party facts are identical to the source. Choose corrected facts or an existing different party.',$changed);
    $shared=[];$workFences=[];$affectedCount=0;
    foreach($changedWorks as $workId=>$work){
        $q=$pdo->prepare('SELECT 1 FROM music_recordings_v1 WHERE work_id=? AND workspace_id<>? LIMIT 1');$q->execute([$workId,$workspaceId]);
        if($q->fetchColumn())$blockers[]=music_catalog_review_blocker_v1('mapping_unavailable','This composition has an inconsistent workspace reference. Review its mapping first.',[],$workId);
        $q=$pdo->prepare('SELECT * FROM music_recordings_v1 WHERE workspace_id=? AND work_id=? ORDER BY catalog_track_id LIMIT 401'.$lock);$q->execute([$workspaceId,$workId]);$linked=$q->fetchAll(PDO::FETCH_ASSOC);$affectedCount+=count($linked);
        if($affectedCount>400)throw new RuntimeException('This selection affects more than 400 linked recordings. Review fewer compositions at a time.',422);
        $affected=[];$missing=[];$reviewed=[];
        foreach($linked as $row){
            $cid=(int)$row['catalog_track_id'];$chosen=in_array($cid,$ids,true);$catalog=$factsById[$cid]['catalog']??music_song_metadata_v1_catalog($pdo,$workspaceId,$cid);
            if(!$chosen)$missing[]=$cid;if($chosen)$reviewed[]=music_catalog_review_fence_v1($factsById[$cid]);
            $archived=$row['archived_at']!==null;
            $affected[]=['catalog_track_id'=>$cid,'recording_id'=>$row['recording_id'],'title'=>$catalog?(string)$catalog['title']:'Unavailable recording','archived'=>$archived,'selected'=>$chosen,
                'editor_url'=>$catalog?music_catalog_review_editor_v1($workspaceId,$cid,$group,$archived):null];
            if($archived)$blockers[]=music_catalog_review_blocker_v1('archived_linked_recording','Restore this linked archived song before changing the shared composition.',[$cid],$workId);
            if(!$catalog)$blockers[]=music_catalog_review_blocker_v1('mapping_unavailable','A linked recording has no current catalog song. Review the mapping first.',[$cid],$workId);
        }
        if($missing)$blockers[]=music_catalog_review_blocker_v1('shared_selection_incomplete','Select every linked song and preview again before changing a shared composition.',$missing,$workId);
        if(count($linked)>50)$blockers[]=music_catalog_review_blocker_v1('shared_work_too_large','This composition has more than 50 linked recordings and cannot fit one reviewed batch.',array_column($affected,'catalog_track_id'),$workId);
        $shared[]=['work_id'=>$workId,'work_revision'=>(int)$work['revision'],'title'=>(string)$work['title'],'affected'=>$affected,'missing_catalog_track_ids'=>$missing,'complete'=>!$missing];
        $workFences[]=['work_id'=>$workId,'revision'=>(int)$work['revision'],'metadata_hash'=>hash('sha256',$work['metadata_json']),
            'affected'=>array_map(static fn(array $row):array=>['catalog_track_id'=>(int)$row['catalog_track_id'],'recording_id'=>$row['recording_id'],'archived'=>$row['archived_at']!==null],$linked),'recordings'=>$reviewed];
    }
    if(!$changed)$blockers[]=music_catalog_review_blocker_v1('no_changes','No selected song contains a different exact source party and role to replace.',$ids);
    $unique=[];foreach($blockers as $blocker)$unique[music_catalog_review_encode_v1($blocker)]=$blocker;$blockers=array_values($unique);
    $plan=['id'=>$id,'expires_at'=>gmdate('c',$expires),'status'=>$blockers?'blocked':'ready','owner_user_id'=>$scope['owner_user_id'],'workspace_id'=>$workspaceId,
        'change'=>$change,'selected'=>$selected,'changed'=>$changed,'unchanged'=>$unchanged,'shared_works'=>$shared,'can_commit'=>!$blockers,'blockers'=>$blockers];
    return ['plan'=>$plan,'fences'=>$fences,'work_fences'=>$workFences];
}

function music_catalog_review_saved_v1(PDO $pdo,array $scope,string $previewId,string $planHash,bool $lock=false): array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$previewId)||!preg_match('/\A[a-f0-9]{64}\z/D',$planHash))throw new RuntimeException('Choose the exact saved review.',422);
    $q=$pdo->prepare('SELECT * FROM music_catalog_review_plans_v1 WHERE id=? AND workspace_id=? AND user_id=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$previewId,$scope['workspace']['id'],$scope['owner_user_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('This saved review is unavailable.',404);
    $stored=music_catalog_review_decode_v1($row['plan_json']);$request=music_catalog_review_decode_v1($row['request_json']);
    if(!hash_equals($row['plan_hash'],$planHash)||!hash_equals($row['plan_hash'],hash('sha256',music_catalog_review_encode_v1($stored)))
        ||!hash_equals($row['request_hash'],hash('sha256',music_catalog_review_encode_v1($request)))||($stored['plan']['id']??null)!==$previewId
        ||($stored['plan']['owner_user_id']??null)!==$scope['owner_user_id']||($stored['plan']['workspace_id']??null)!==$scope['workspace']['id'])
        throw new RuntimeException('The saved review evidence changed.',409);
    return ['row'=>$row,'stored'=>$stored];
}

function music_catalog_review_assert_current_v1(PDO $pdo,array $scope,array $stored,bool $lock=false): void
{
    $wid=$scope['workspace']['id'];$change=$stored['plan']['change'];
    $source=music_catalog_review_party_v1($pdo,$wid,$change['source']['party_id'],$lock);
    if(music_catalog_review_encode_v1($source)!==music_catalog_review_encode_v1(array_intersect_key($change['source'],array_flip(['party_id','name','ipi','pro']))))throw new RuntimeException('The reviewed source party changed.',409);
    if($change['target']['kind']==='existing'){
        $target=music_catalog_review_party_v1($pdo,$wid,$change['target']['party_id'],$lock);
        if(music_catalog_review_encode_v1($target)!==music_catalog_review_encode_v1(array_intersect_key($change['target'],array_flip(['party_id','name','ipi','pro']))))throw new RuntimeException('The reviewed replacement party changed.',409);
    }
    $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    foreach($stored['fences'] as $before){
        $q=$pdo->prepare('SELECT * FROM artist_catalog_tracks_v181 WHERE workspace_id=? AND id=?'.$suffix);$q->execute([$wid,$before['catalog_track_id']]);$catalog=$q->fetch(PDO::FETCH_ASSOC);
        if(!$catalog)throw new RuntimeException('A selected song is no longer available. Review the selection again.',409);
        $facts=music_catalog_review_facts_v1($pdo,$wid,$catalog,$lock);
        if(music_catalog_review_encode_v1(music_catalog_review_fence_v1($facts))!==music_catalog_review_encode_v1($before)||$facts['mapping']!==null||$facts['invalid'])
            throw new RuntimeException('A selected song changed. Preview the entire replacement again; no batch changes were applied.',409);
    }
    foreach($stored['work_fences'] as $work){
        $q=$pdo->prepare('SELECT 1 FROM music_recordings_v1 WHERE work_id=? AND workspace_id<>? LIMIT 1');$q->execute([$work['work_id'],$wid]);if($q->fetchColumn())throw new RuntimeException('The shared composition mapping changed.',409);
        $q=$pdo->prepare('SELECT catalog_track_id,recording_id,archived_at FROM music_recordings_v1 WHERE workspace_id=? AND work_id=? ORDER BY catalog_track_id LIMIT 401'.$suffix);$q->execute([$wid,$work['work_id']]);
        $current=array_map(static fn(array $row):array=>['catalog_track_id'=>(int)$row['catalog_track_id'],'recording_id'=>$row['recording_id'],'archived'=>$row['archived_at']!==null],$q->fetchAll(PDO::FETCH_ASSOC));
        if(music_catalog_review_encode_v1($current)!==music_catalog_review_encode_v1($work['affected']))throw new RuntimeException('The shared composition gained or lost a linked recording. Select all affected songs and preview again.',409);
    }
}

function music_catalog_review_plan_view_v1(PDO $pdo,array $scope,array $saved): array
{
    $row=$saved['row'];$stored=$saved['stored'];$plan=$stored['plan'];$plan['plan_hash']=$row['plan_hash'];$plan['expires_at']=gmdate('c',(int)$row['expires_at']);$receipt=null;
    if($row['committed_at']!==null){$plan['status']='committed';$plan['can_commit']=false;$receipt=music_catalog_review_decode_v1((string)$row['receipt_json']);}
    elseif((int)$row['expires_at']<time()){$plan['status']='expired';$plan['can_commit']=false;}
    else{
        try{music_catalog_review_assert_current_v1($pdo,$scope,$stored);}
        catch(RuntimeException $error){if($error instanceof PDOException||!in_array((int)$error->getCode(),[404,409],true))throw $error;
            $plan['status']='stale';$plan['can_commit']=false;$plan['blockers'][]=music_catalog_review_blocker_v1('stale','The saved selection or contributor facts changed. Keep your draft and preview it again.');}
    }
    return ['plan'=>$plan,'receipt'=>$receipt];
}

function music_catalog_review_preview_v1(PDO $pdo,array $user,int $workspaceId,array $input): array
{
    if($pdo->inTransaction())throw new RuntimeException('Open a review outside an existing transaction.',409);
    $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);$request=music_catalog_review_request_v1($input);$key=hash('sha256',$request['request_id']);
    $body=music_catalog_review_encode_v1($request);$hash=hash('sha256',$body);
    $result=music_catalog_review_transaction_v1($pdo,$workspaceId,function()use($pdo,$user,$workspaceId,$request,$key,$body,$hash):array{
        $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId,true);
        $q=$pdo->prepare('SELECT id,request_hash,plan_hash FROM music_catalog_review_plans_v1 WHERE workspace_id=? AND user_id=? AND request_key=?');$q->execute([$workspaceId,$scope['owner_user_id'],$key]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){if(!hash_equals($prior['request_hash'],$hash))throw new RuntimeException('This preview request already belongs to different reviewed changes.',409);return ['id'=>$prior['id'],'hash'=>$prior['plan_hash'],'replayed'=>true];}
        $id=bin2hex(random_bytes(16));$expires=time()+1800;$stored=music_catalog_review_build_v1($pdo,$scope,$request,$id,$expires);$json=music_catalog_review_encode_v1($stored);
        if(strlen($json)>1048576)throw new RuntimeException('This review is too large. Select fewer compositions.',422);$planHash=hash('sha256',$json);
        $pdo->prepare('INSERT INTO music_catalog_review_plans_v1(id,workspace_id,user_id,request_key,request_hash,request_json,plan_json,plan_hash,created_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id,$workspaceId,$scope['owner_user_id'],$key,$hash,$body,$json,$planHash,gmdate('Y-m-d H:i:s'),$expires]);
        music_catalog_review_scope_v1($pdo,$user,$workspaceId,true);
        return ['id'=>$id,'hash'=>$planHash,'replayed'=>false];
    });
    $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);$saved=music_catalog_review_saved_v1($pdo,$scope,$result['id'],$result['hash']);$view=music_catalog_review_plan_view_v1($pdo,$scope,$saved);
    music_catalog_review_scope_v1($pdo,$user,$workspaceId);return music_catalog_review_response_v1($scope,$view+['replayed'=>$result['replayed']]);
}

function music_catalog_review_read_v1(PDO $pdo,array $user,int $workspaceId,array $input): array
{
    if($pdo->inTransaction())throw new RuntimeException('Open a review outside an existing transaction.',409);
    $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);
    if(array_key_exists('catalog_track_ids',$input)){
        music_catalog_review_fields_v1($input,['catalog_track_ids']);$ids=music_catalog_review_ids_v1($input['catalog_track_ids']);$items=[];$collected=[];$options=[];$unavailable=[];
        foreach($ids as $id){
            $catalog=music_song_metadata_v1_catalog($pdo,$workspaceId,$id);if(!$catalog){$unavailable[]=$id;continue;}
            $facts=music_catalog_review_facts_v1($pdo,$workspaceId,$catalog);$item=music_catalog_review_item_v1($pdo,$workspaceId,$facts);$items[]=$item;$collected[]=['facts'=>$facts,'item'=>$item];
            foreach($item['credits'] as $group=>$credits)foreach($credits as $credit){$key=$group."\0".$credit['party_id']."\0".$credit['role'];
                if(!isset($options[$key]))$options[$key]=['group'=>$group]+$credit+['catalog_track_ids'=>[]];$options[$key]['catalog_track_ids'][]=$id;}
        }
        music_catalog_review_current_items_v1($pdo,$workspaceId,$collected);
        $body=['selection'=>['items'=>$items,'unavailable_catalog_track_ids'=>$unavailable,'source_options'=>array_values($options)]];
    }else{
        music_catalog_review_fields_v1($input,['preview_id','plan_hash']);if(!is_string($input['preview_id']??null)||!is_string($input['plan_hash']??null))throw new RuntimeException('Choose the exact saved review.',422);
        $body=music_catalog_review_plan_view_v1($pdo,$scope,music_catalog_review_saved_v1($pdo,$scope,$input['preview_id'],$input['plan_hash']));
    }
    $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);return music_catalog_review_response_v1($scope,$body);
}

function music_catalog_review_performer_v1(PDO $pdo,array $scope,array $before,array $source,array $target): array
{
    $wid=$scope['workspace']['id'];$cid=$before['catalog_track_id'];$catalog=music_song_metadata_v1_catalog($pdo,$wid,$cid);$row=music_song_metadata_v1_row($pdo,$wid,$cid,true);
    $work=music_song_metadata_v1_work_row($pdo,$wid,$row['work_id'],true);$metadata=music_song_metadata_v1_decode($row['metadata_json']);
    $change=music_song_metadata_v1_reviewed_credit_list($metadata['performers']??[],$source,$target);if(!$change['changed'])throw new RuntimeException('The reviewed performer credit changed.',409);
    $next=$metadata;$next['performers']=$change['credits'];
    music_song_metadata_v1_save($pdo,$wid,$scope['user'],$catalog,['metadata_revision'=>(int)$row['revision'],'music_metadata'=>$next]);
    $after=music_song_metadata_v1_row($pdo,$wid,$cid,true);$afterCatalog=music_song_metadata_v1_catalog($pdo,$wid,$cid);$afterWork=music_song_metadata_v1_work_row($pdo,$wid,$row['work_id'],true);
    $afterMetadata=music_song_metadata_v1_decode($after['metadata_json']);$unchanged=$metadata;$unchangedAfter=$afterMetadata;unset($unchanged['performers'],$unchangedAfter['performers']);
    if(music_catalog_review_encode_v1($catalog)!==music_catalog_review_encode_v1($afterCatalog)||music_catalog_review_encode_v1($work)!==music_catalog_review_encode_v1($afterWork)
        ||$row['recording_id']!==$after['recording_id']||$row['work_id']!==$after['work_id']||$row['current_asset_id']!==$after['current_asset_id']
        ||$row['source_track_id']!==$after['source_track_id']||$row['archived_at']!==$after['archived_at']
        ||music_catalog_review_encode_v1($unchanged)!==music_catalog_review_encode_v1($unchangedAfter))
        throw new RuntimeException('This song needs an individual metadata or asset review before a contributor-only batch. No batch changes were applied.',409);
    return ['catalog_track_id'=>$cid,'recording_id'=>$after['recording_id'],'work_id'=>$after['work_id'],'revision'=>music_catalog_revision($afterCatalog),
        'metadata_revision'=>(int)$after['revision'],'work_revision'=>(int)$afterWork['revision']];
}

function music_catalog_review_commit_v1(PDO $pdo,array $user,int $workspaceId,string $previewId,string $planHash): array
{
    if($pdo->inTransaction())throw new RuntimeException('Commit a review outside an existing transaction.',409);
    music_catalog_review_scope_v1($pdo,$user,$workspaceId);
    $result=music_catalog_review_transaction_v1($pdo,$workspaceId,function()use($pdo,$user,$workspaceId,$previewId,$planHash):array{
        $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId,true);$saved=music_catalog_review_saved_v1($pdo,$scope,$previewId,$planHash,true);$row=$saved['row'];$stored=$saved['stored'];$plan=$stored['plan'];
        if($row['committed_at']!==null)return ['receipt'=>music_catalog_review_decode_v1((string)$row['receipt_json']),'replayed'=>true];
        if((int)$row['expires_at']<time())throw new RuntimeException('This review expired. Keep the draft and preview it again.',410);
        if(!$plan['can_commit'])throw new RuntimeException('Resolve the review blockers and create a new preview before applying changes.',409);
        music_catalog_review_assert_current_v1($pdo,$scope,$stored,true);$change=$plan['change'];$source=$change['source'];$target=$change['target'];
        $targetInput=$target['kind']==='existing'?array_intersect_key($target,array_flip(['party_id','name','ipi','pro'])):array_intersect_key($target,array_flip(['name','ipi','pro']));
        $target=music_song_metadata_v1_party($pdo,$workspaceId,$scope['owner_user_id'],$targetInput+['role'=>$source['role']]);$results=[];
        if($change['group']==='performers'){
            foreach($stored['fences'] as $before)if(in_array($before['catalog_track_id'],$plan['changed'],true))$results[]=music_catalog_review_performer_v1($pdo,$scope,$before,$source,$target);
        }else foreach($stored['work_fences'] as $work)$results=array_merge($results,music_song_metadata_v1_reviewed_shared_credit($pdo,$workspaceId,$scope['user'],
            array_intersect_key($work,array_flip(['work_id','revision','metadata_hash'])),$work['recordings'],$change['group'],$source,$target));
        usort($results,static fn(array $a,array $b):int=>$a['catalog_track_id']<=>$b['catalog_track_id']);
        if(array_column($results,'catalog_track_id')!==$plan['changed'])throw new RuntimeException('The reviewed affected song set changed. No batch changes were applied.',409);
        music_catalog_review_scope_v1($pdo,$user,$workspaceId,true);
        $at=gmdate('Y-m-d H:i:s');$receipt=['preview_id'=>$previewId,'plan_hash'=>$planHash,'committed_at'=>gmdate('c'),'changed'=>$plan['changed'],'unchanged'=>$plan['unchanged'],
            'target'=>array_intersect_key($target,array_flip(['party_id','name','ipi','pro'])),'results'=>$results];
        $q=$pdo->prepare('UPDATE music_catalog_review_plans_v1 SET committed_at=?,receipt_json=? WHERE id=? AND workspace_id=? AND user_id=? AND committed_at IS NULL');$q->execute([$at,music_catalog_review_encode_v1($receipt),$previewId,$workspaceId,$scope['owner_user_id']]);
        if($q->rowCount()!==1)throw new RuntimeException('Another request completed this review. Retry its saved reference.',409);
        return ['receipt'=>$receipt,'replayed'=>false];
    });
    $scope=music_catalog_review_scope_v1($pdo,$user,$workspaceId);return music_catalog_review_response_v1($scope,$result);
}
