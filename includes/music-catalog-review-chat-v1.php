<?php
declare(strict_types=1);

// Keep capability inventory light. Native catalog dependencies load at execution.
require_once __DIR__.'/music-analytics-v1.php';
require_once __DIR__.'/agent-tool-receipts-v1.php';
const VP3_MUSIC_CATALOG_CHECK_PROTOCOL_V1='vp3_music_catalog_check_v1';

function vp3_music_catalog_check_schema_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install catalog checks outside a transaction.',409);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $id=$sqlite?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $text=$sqlite?'TEXT':'LONGTEXT';$tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_catalog_review_results_v1 (
        generation {$id},id CHAR(32) NOT NULL UNIQUE,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
        kind VARCHAR(8) NOT NULL,request_key CHAR(36) NOT NULL UNIQUE,request_hash CHAR(64) NOT NULL,
        request_json {$text} NOT NULL,requested_conversation_id BIGINT NOT NULL,origin_conversation_id BIGINT NOT NULL,
        user_message_id BIGINT NOT NULL,assistant_message_id BIGINT NULL,query_hash CHAR(64) NOT NULL,
        workspace_id BIGINT NOT NULL,workspace_owner_user_id BIGINT NOT NULL,
        result_hash CHAR(64) NOT NULL,result_json {$text} NOT NULL,created_ms BIGINT NOT NULL
    ){$tail}");
    if($sqlite)$pdo->exec('CREATE INDEX IF NOT EXISTS music_catalog_check_last_v1 ON music_catalog_review_results_v1(owner_user_id,agent_id,generation)');
    else{
        $q=$pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');
        $q->execute(['music_catalog_review_results_v1','music_catalog_check_last_v1']);
        if(!$q->fetchColumn())$pdo->exec('CREATE INDEX music_catalog_check_last_v1 ON music_catalog_review_results_v1(owner_user_id,agent_id,generation)');
    }
}
function vp3_music_catalog_check_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT generation,id,owner_user_id,agent_id,kind,request_key,request_hash,request_json,requested_conversation_id,origin_conversation_id,user_message_id,assistant_message_id,query_hash,workspace_id,workspace_owner_user_id,result_hash,result_json,created_ms FROM music_catalog_review_results_v1 WHERE 1=0');$pdo->query('SELECT id,preview_hash,applied_request_key FROM music_catalog_review_previews_v1 WHERE 1=0');$pdo->query('SELECT request_kind,result_json FROM music_catalog_requests_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
function vp3_music_catalog_check_error_v1(string $code,int $status,string $message): never
{ music_analytics_v1_error($code,$status,$message); }
function vp3_music_catalog_check_fields_v1(array $value,array $allowed): void
{ if(array_diff(array_keys($value),$allowed))vp3_music_catalog_check_error_v1('invalid_request',422,'Unexpected catalog check field.'); }
/** Canonical check identities remain independent of the report storage format. */
function vp3_music_catalog_check_json_v1(mixed $value): string
{
    if(is_array($value)){
        if(!array_is_list($value))ksort($value,SORT_STRING);
        foreach($value as &$item)if(is_array($item))$item=json_decode(vp3_music_catalog_check_json_v1($item),true,64,JSON_THROW_ON_ERROR);
        unset($item);
    }
    return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}
function vp3_music_catalog_check_decode_v1(string $value): array
{
    if(strlen($value)>262144)vp3_music_catalog_check_error_v1('snapshot_unavailable',409,'This saved catalog check is unavailable.');
    try{$decoded=json_decode($value,true,64,JSON_THROW_ON_ERROR);}catch(JsonException){$decoded=null;}
    if(!is_array($decoded))vp3_music_catalog_check_error_v1('snapshot_unavailable',409,'This saved catalog check is unavailable.');
    return $decoded;
}
function vp3_music_catalog_check_hash_v1(mixed $value): string
{ return hash('sha256',vp3_music_catalog_check_json_v1($value)); }
function vp3_music_catalog_check_request_key_v1(mixed $value): string
{
    if(!is_string($value)||!preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/iD',$value))
        vp3_music_catalog_check_error_v1('invalid_request',422,'Use one valid catalog check request identifier.');
    return strtolower($value);
}
function vp3_music_catalog_check_begin_v1(PDO $pdo): void
{
    if($pdo->inTransaction())vp3_music_catalog_check_error_v1('transaction_boundary_required',409,'Use a separate catalog check transaction.');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
}
function vp3_music_catalog_check_scope_v1(PDO $pdo,array $user,int $agentId,int $conversationId): array
{
    require_once __DIR__.'/music-performance-v1.php';
    return vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
}
function vp3_music_catalog_check_native_v1(): void
{ require_once __DIR__.'/music-catalog-review-v1.php'; }

function vp3_music_catalog_check_reference_v1(array $reference): array
{
    vp3_music_catalog_check_fields_v1($reference,['kind','id']);
    if(($reference['kind']??null)!=='check'||!is_string($reference['id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$reference['id']))
        vp3_music_catalog_check_error_v1('invalid_request',422,'Choose an exact saved catalog check.');
    return ['kind'=>'check','id'=>$reference['id']];
}

function vp3_music_catalog_check_request_row_v1(PDO $pdo,string $key,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM music_catalog_review_results_v1 WHERE request_key=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$key]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_music_catalog_check_row_v1(PDO $pdo,array $reference,bool $lock=false): array
{
    $reference=vp3_music_catalog_check_reference_v1($reference);
    $q=$pdo->prepare('SELECT * FROM music_catalog_review_results_v1 WHERE id=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$reference['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)vp3_music_catalog_check_error_v1('snapshot_unavailable',404,'This saved catalog check is unavailable.');
    return $row;
}

function vp3_music_catalog_check_identity_v1(array $scope,array $request,array $context): array
{
    $kind=$context['kind']??null;$cid=$context['requested_conversation_id']??null;
    if(!in_array($kind,['api','chat'],true)||!is_int($cid)||$cid<0||$cid>9007199254740991||($kind==='api'&&$cid!==$scope['conversation_id']))
        vp3_music_catalog_check_error_v1('invalid_request',422,'The original catalog check scope is required.');
    $identity=['kind'=>$kind,'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$scope['agent_id'],'request_key'=>vp3_music_catalog_check_request_key_v1($context['request_id']??null),'requested_conversation_id'=>$cid];
    if($kind==='chat'){
        $hash=$context['query_hash']??null;
        if(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))vp3_music_catalog_check_error_v1('invalid_request',422,'The original Chat request is required.');
        $identity['query_hash']=$hash;
    }else $identity['request']=$request;
    return $identity;
}

function vp3_music_catalog_check_request_match_v1(array $row,array $identity): void
{
    if((int)$row['owner_user_id']!==$identity['owner_user_id']||(int)$row['agent_id']!==$identity['agent_id'])
        vp3_music_catalog_check_error_v1('permission_denied',403,'This catalog check request belongs to another private scope.');
    if(!hash_equals((string)$row['request_hash'],vp3_music_catalog_check_hash_v1($identity)))
        vp3_music_catalog_check_error_v1('request_conflict',409,'This request already belongs to different catalog check content or Chat scope.');
}

function vp3_music_catalog_check_user_turn_v1(PDO $pdo,array $scope,int $messageId,string $queryHash): void
{
    $q=$pdo->prepare('SELECT conversation_id,user_id,role,message FROM chat_messages WHERE id=?');$q->execute([$messageId]);$message=$q->fetch(PDO::FETCH_ASSOC);
    if(!$message||$message['role']!=='user'||(int)$message['conversation_id']!==$scope['conversation_id']||(int)$message['user_id']!==$scope['owner_user_id']
        ||!hash_equals($queryHash,hash('sha256',trim((string)$message['message']))))
        vp3_music_catalog_check_error_v1('request_conflict',409,'The original private Chat request could not be verified.');
}

function vp3_music_catalog_check_marker_v1(array $projection): array
{
    if(isset($projection['check']))$projection=$projection['check'];
    if(isset($projection['music_catalog_check_v1']))$projection=$projection['music_catalog_check_v1'];
    foreach(['owner_user_id','agent_id','conversation_id'] as $key)if(!is_int($projection[$key]??null)||$projection[$key]<($key==='agent_id'?0:1)||$projection[$key]>9007199254740991)vp3_music_catalog_check_error_v1('invalid_request',422,'Invalid saved catalog check scope.');
    if(($projection['protocol']??null)!==VP3_MUSIC_CATALOG_CHECK_PROTOCOL_V1||!is_string($projection['result_hash']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$projection['result_hash'])||!is_array($projection['reference']??null))vp3_music_catalog_check_error_v1('invalid_request',422,'Invalid saved catalog check reference.');
    return ['protocol'=>VP3_MUSIC_CATALOG_CHECK_PROTOCOL_V1,'owner_user_id'=>$projection['owner_user_id'],'agent_id'=>$projection['agent_id'],'conversation_id'=>$projection['conversation_id'],'reference'=>vp3_music_catalog_check_reference_v1($projection['reference']),'result_hash'=>$projection['result_hash']];
}

function vp3_music_catalog_check_bound_message_v1(PDO $pdo,array $row): void
{
    if($row['kind']!=='chat'||$row['assistant_message_id']===null)return;
    $q=$pdo->prepare('SELECT conversation_id,role,context_json FROM chat_messages WHERE id=?');$q->execute([(int)$row['assistant_message_id']]);$message=$q->fetch(PDO::FETCH_ASSOC);
    if(!$message||$message['role']!=='assistant'||(int)$message['conversation_id']!==(int)$row['origin_conversation_id'])vp3_music_catalog_check_error_v1('snapshot_unavailable',404,'The original catalog check message is unavailable.');
    $context=vp3_music_catalog_check_decode_v1((string)$message['context_json']);$marker=$context['music_catalog_check_v1']??null;
    $expected=['protocol'=>VP3_MUSIC_CATALOG_CHECK_PROTOCOL_V1,'owner_user_id'=>(int)$row['owner_user_id'],'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['origin_conversation_id'],'reference'=>['kind'=>'check','id'=>$row['id']],'result_hash'=>$row['result_hash']];
    if(!is_array($marker)||vp3_music_catalog_check_json_v1(vp3_music_catalog_check_marker_v1($marker))!==vp3_music_catalog_check_json_v1($expected))vp3_music_catalog_check_error_v1('snapshot_unavailable',409,'The original catalog check message binding changed.');
}

function vp3_music_catalog_check_chat_principal_v1(array $scope,array $principal): void
{
    if(($principal['kind']??null)!==($scope['principal']['kind']??null)||(int)($principal['agent_id']??0)!==$scope['agent_id']
        ||($scope['agent_id']>0&&(int)($principal['owner_user_id']??0)!==$scope['owner_user_id']))
        vp3_music_catalog_check_error_v1('permission_denied',403,'Use the current owner Agent in a private Chat.');
}

function vp3_music_catalog_check_permission_v1(PDO $pdo,array $user): bool
{
    try{
        vp3_music_catalog_check_native_v1();
        $q=$pdo->query('SELECT id FROM artist_workspaces_v181 ORDER BY id');
        while(($id=$q->fetchColumn())!==false){
            try{vp3_music_catalog_review_scope_v1($pdo,$user,(int)$id);return true;}catch(Throwable){}
        }
    }catch(Throwable){}
    return false;
}

function vp3_music_catalog_check_workspace_v1(PDO $pdo,array $scope,int $workspaceId): array
{
    vp3_music_catalog_check_native_v1();
    vp3_music_catalog_review_scope_v1($pdo,$scope['user'],$workspaceId,['agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id']]);
    if($scope['agent_id']>0&&!user_data_policy_can_use_v236($pdo,$scope['principal'],$scope['owner_user_id'],'music_catalog',(string)$workspaceId,false))
        vp3_music_catalog_check_error_v1('permission_denied',403,'This Agent cannot read the selected workspace catalog.');
    $q=$pdo->prepare('SELECT id,artist_user_id,workspace_name FROM artist_workspaces_v181 WHERE id=?');
    $q->execute([$workspaceId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||(int)$row['artist_user_id']<1)vp3_music_catalog_check_error_v1('workspace_unavailable',403,'The selected workspace is unavailable.');
    return $row;
}

function vp3_music_catalog_check_authorize_row_v1(PDO $pdo,array $scope,array $row): array
{
    if((int)$row['owner_user_id']!==$scope['owner_user_id']||(int)$row['agent_id']!==$scope['agent_id'])
        vp3_music_catalog_check_error_v1('check_unavailable',404,'This catalog check belongs to another private scope.');
    $origin=vp3_music_catalog_check_scope_v1($pdo,$scope['user'],$scope['agent_id'],(int)$row['origin_conversation_id']);
    $workspace=vp3_music_catalog_check_workspace_v1($pdo,$origin,(int)$row['workspace_id']);
    if((int)$workspace['artist_user_id']!==(int)$row['workspace_owner_user_id'])
        vp3_music_catalog_check_error_v1('workspace_unavailable',403,'The workspace owner changed. Request a fresh catalog check.');
    if($row['kind']==='chat')vp3_music_catalog_check_user_turn_v1($pdo,$origin,(int)$row['user_message_id'],(string)$row['query_hash']);
    elseif($row['kind']!=='api'||(int)$row['user_message_id']!==0)
        vp3_music_catalog_check_error_v1('check_unavailable',409,'The saved catalog check origin is invalid.');
    $saved=vp3_music_catalog_check_decode_v1((string)$row['result_json']);
    if(!hash_equals((string)$row['result_hash'],vp3_music_catalog_check_hash_v1($saved)))
        vp3_music_catalog_check_error_v1('check_unavailable',409,'The saved catalog check changed.');
    $binding=['owner_user_id'=>(int)$row['owner_user_id'],'agent_id'=>(int)$row['agent_id'],
        'conversation_id'=>(int)$row['origin_conversation_id'],'user_message_id'=>(int)$row['user_message_id'],
        'workspace_id'=>(int)$row['workspace_id'],'workspace_owner_user_id'=>(int)$row['workspace_owner_user_id'],'kind'=>$row['kind']];
    if(vp3_music_catalog_check_json_v1($saved['binding']??null)!==vp3_music_catalog_check_json_v1($binding)
        ||!is_array($saved['refs']??null)||count($saved['refs'])>25||!is_array($saved['filters']??null)||!is_array($saved['coverage']??null))
        vp3_music_catalog_check_error_v1('check_unavailable',409,'The catalog source binding changed.');
    $request=vp3_music_catalog_check_decode_v1((string)$row['request_json']);
    if(vp3_music_catalog_check_json_v1($request)!==vp3_music_catalog_check_json_v1(['workspace_id'=>(int)$row['workspace_id'],'filters'=>$saved['filters']]))
        vp3_music_catalog_check_error_v1('check_unavailable',409,'The catalog filters changed.');
    $identity=vp3_music_catalog_check_identity_v1($origin,$request,['kind'=>$row['kind'],'request_id'=>$row['request_key'],
        'requested_conversation_id'=>(int)$row['requested_conversation_id'],'query_hash'=>$row['query_hash']]);
    vp3_music_catalog_check_request_match_v1($row,$identity);
    vp3_music_catalog_check_bound_message_v1($pdo,$row);
    return $saved;
}

/** Exact URLs come from the native destination builder; no model-provided URL is accepted. */
function vp3_music_catalog_check_open_url_v1(int $workspace,array $filters): string
{
    return vp3_music_catalog_review_destination_href_v1($workspace,$filters);
}

/** Only this allowlist reaches Chat. Private rights, contacts and full credit facts never do. */
function vp3_music_catalog_check_item_v1(array $row): array
{
    $status=$row['status']??'unavailable';
    $state=$status==='unchanged'?'current':$status;
    $id=(int)($row['reference']['catalog_track_id']??0);
    $row=is_array($row['item']??null)?$row['item']:[];
    if(!in_array($state,['current','stale','unavailable'],true))$state='stale';
    if($state!=='current')return ['catalog_track_id'=>$id,'recording_id'=>null,'work_id'=>null,
        'title'=>$state==='unavailable'?'Catalog item unavailable':'Catalog item changed',
        'album_title'=>null,'version_label'=>'','archived'=>false,'published'=>false,'state'=>$state,'findings'=>[],'actions'=>[]];
    $findings=[];
    foreach($row['findings']??[] as $finding){
        $findings[]=['code'=>(string)$finding['code'],'category'=>(string)$finding['category'],
            'message'=>(string)$finding['message'],'actions'=>$finding['actions']??[]];
    }
    return ['catalog_track_id'=>$id,'recording_id'=>$row['recording_id']??null,'work_id'=>$row['work_id']??null,
        'title'=>(string)($row['title']??''),'album_title'=>$row['album']['title']??null,
        'version_label'=>(string)($row['recording_version']??''),'archived'=>(bool)($row['archived']??false),
        'published'=>(bool)($row['published']??false),'state'=>'current','findings'=>$findings,'actions'=>$row['actions']??[]];
}

function vp3_music_catalog_check_projection_v1(PDO $pdo,array $scope,array $row): array
{
    $saved=vp3_music_catalog_check_authorize_row_v1($pdo,$scope,$row);
    $current=vp3_music_catalog_review_read_refs_v1($pdo,$scope['user'],(int)$row['workspace_id'],$saved['refs'],['agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id']]);
    $items=array_map('vp3_music_catalog_check_item_v1',$current['items']);
    $stale=count(array_filter($items,static fn(array $item):bool=>$item['state']!=='current'));
    $workspace=vp3_music_catalog_check_workspace_v1($pdo,$scope,(int)$row['workspace_id']);
    $result=['protocol'=>VP3_MUSIC_CATALOG_CHECK_PROTOCOL_V1,'owner_user_id'=>$scope['owner_user_id'],
        'agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id'],
        'origin'=>['conversation_id'=>(int)$row['origin_conversation_id'],'message_id'=>$row['assistant_message_id']===null?null:(int)$row['assistant_message_id']],
        'reference'=>['kind'=>'check','id'=>$row['id']],'result_hash'=>$row['result_hash'],
        'workspace'=>['id'=>(int)$row['workspace_id'],'name'=>music_analytics_v1_text($workspace['workspace_name'])],
        'checked_at'=>gmdate('c',intdiv((int)$row['created_ms'],1000)),'revalidated_at'=>gmdate('c'),
        'filters'=>$saved['filters'],'coverage'=>$saved['coverage'],'revalidation'=>$current['coverage'],'items'=>$items,'stale'=>$stale>0,'stale_count'=>$stale,
        'actions'=>['open_review'=>['label'=>'Open catalog review','url'=>vp3_music_catalog_check_open_url_v1((int)$row['workspace_id'],$saved['filters'])],
            'refresh'=>['action'=>'check','workspace_id'=>(int)$row['workspace_id'],'filters'=>$saved['filters']]]];
    vp3_music_catalog_check_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id']);
    vp3_music_catalog_check_authorize_row_v1($pdo,$scope,$row);
    return $result;
}

function vp3_music_catalog_check_read_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $reference,string $resultHash): array
{
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$resultHash))vp3_music_catalog_check_error_v1('invalid_request',422,'Choose an exact catalog check.');
    $scope=vp3_music_catalog_check_scope_v1($pdo,$user,$agentId,$conversationId);
    if(!vp3_music_catalog_check_ready_v1($pdo))vp3_music_catalog_check_error_v1('upgrade_required',503,'Run Database Upgrade to enable catalog checks.');
    $row=vp3_music_catalog_check_row_v1($pdo,$reference);
    if(!hash_equals((string)$row['result_hash'],$resultHash))vp3_music_catalog_check_error_v1('check_unavailable',409,'The catalog reference changed.');
    return vp3_music_catalog_check_projection_v1($pdo,$scope,$row);
}

/** An explicit request scans once. Retained reads use only the bounded immutable identities. */
function vp3_music_catalog_check_check_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $request,array $context=[]): array
{
    if($pdo->inTransaction())vp3_music_catalog_check_error_v1('transaction_boundary_required',409,'Request the catalog check outside a transaction.');
    $scope=vp3_music_catalog_check_scope_v1($pdo,$user,$agentId,$conversationId);
    if(!vp3_music_catalog_check_ready_v1($pdo))vp3_music_catalog_check_error_v1('upgrade_required',503,'Run Database Upgrade to enable catalog checks.');
    vp3_music_catalog_check_native_v1();
    vp3_music_catalog_check_fields_v1($request,['workspace_id','filters']);
    $workspaceId=music_analytics_v1_integer($request['workspace_id']??null,1,2147483647);
    if(!is_array($request['filters']??null))vp3_music_catalog_check_error_v1('invalid_request',422,'Choose exact catalog filters.');
    $request=['workspace_id'=>$workspaceId,'filters'=>vp3_music_catalog_review_filters_v1($request['filters'])];
    $identity=vp3_music_catalog_check_identity_v1($scope,$request,$context);$key=$identity['request_key'];$kind=$identity['kind'];
    if(($prior=vp3_music_catalog_check_request_row_v1($pdo,$key))!==null){
        vp3_music_catalog_check_request_match_v1($prior,$identity);
        $current=$kind==='chat'?vp3_music_catalog_check_scope_v1($pdo,$user,$agentId,(int)$prior['origin_conversation_id']):$scope;
        return ['check'=>vp3_music_catalog_check_projection_v1($pdo,$current,$prior),'replayed'=>true];
    }
    if($kind==='chat'&&$identity['requested_conversation_id']>0&&$identity['requested_conversation_id']!==$conversationId)
        vp3_music_catalog_check_error_v1('request_conflict',409,'The original private Chat changed.');
    $message=$context['chat_user_message_id']??0;
    if(!is_int($message)||($kind==='chat'&&$message<1)||($kind==='api'&&$message!==0))
        vp3_music_catalog_check_error_v1('invalid_request',422,'The catalog check origin is invalid.');
    if($kind==='chat')vp3_music_catalog_check_user_turn_v1($pdo,$scope,$message,$identity['query_hash']);
    $workspace=vp3_music_catalog_check_workspace_v1($pdo,$scope,$workspaceId);
    $page=vp3_music_catalog_review_list_v1($pdo,$scope['user'],$workspaceId,$request['filters'],null,['agent_id'=>$agentId,'conversation_id'=>$conversationId]);
    if(count($page['items'])>25)throw new LogicException('Catalog list exceeded its bound.');
    $refs=[];
    foreach($page['items'] as $item){
        if(!is_int($item['catalog_track_id']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',(string)($item['revision_fingerprint']??'')))throw new LogicException('Invalid canonical catalog reference.');
        $refs[]=['catalog_track_id'=>$item['catalog_track_id'],'revision_fingerprint'=>$item['revision_fingerprint']];
    }
    $binding=['owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$agentId,'conversation_id'=>$conversationId,'user_message_id'=>$message,
        'workspace_id'=>$workspaceId,'workspace_owner_user_id'=>(int)$workspace['artist_user_id'],'kind'=>$kind];
    $saved=['binding'=>$binding,'filters'=>$request['filters'],'coverage'=>$page['coverage'],'refs'=>$refs];
    $json=vp3_music_catalog_check_json_v1($saved);
    if(strlen($json)>65536)vp3_music_catalog_check_error_v1('check_too_large',422,'Choose a narrower catalog check.');
    $id=bin2hex(random_bytes(16));$created=(int)floor(microtime(true)*1000);
    vp3_music_catalog_check_begin_v1($pdo);
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare('SELECT id FROM users WHERE id=?'.$lock);$q->execute([$scope['owner_user_id']]);
        if(!$q->fetchColumn())vp3_music_catalog_check_error_v1('permission_denied',403,'Account access changed.');
        $prior=vp3_music_catalog_check_request_row_v1($pdo,$key,true);
        if($prior){vp3_music_catalog_check_request_match_v1($prior,$identity);$row=$prior;$replayed=true;}
        else{
            $scope=vp3_music_catalog_check_scope_v1($pdo,$user,$agentId,$conversationId);
            $fresh=vp3_music_catalog_check_workspace_v1($pdo,$scope,$workspaceId);
            if((int)$fresh['artist_user_id']!==$binding['workspace_owner_user_id'])
                vp3_music_catalog_check_error_v1('workspace_unavailable',403,'Workspace ownership changed during the check.');
            if($kind==='chat')vp3_music_catalog_check_user_turn_v1($pdo,$scope,$message,$identity['query_hash']);
            $pdo->prepare('INSERT INTO music_catalog_review_results_v1 (id,owner_user_id,agent_id,kind,request_key,request_hash,request_json,requested_conversation_id,origin_conversation_id,user_message_id,assistant_message_id,query_hash,workspace_id,workspace_owner_user_id,result_hash,result_json,created_ms) VALUES (?,?,?,?,?,?,?,?,?,?,NULL,?,?,?,?,?,?)')
                ->execute([$id,$scope['owner_user_id'],$agentId,$kind,$key,vp3_music_catalog_check_hash_v1($identity),vp3_music_catalog_check_json_v1($request),
                    $identity['requested_conversation_id'],$conversationId,$message,$identity['query_hash']??'',$workspaceId,
                    $binding['workspace_owner_user_id'],hash('sha256',$json),$json,$created]);
            $row=vp3_music_catalog_check_request_row_v1($pdo,$key);$replayed=false;
        }
        vp3_music_catalog_check_authorize_row_v1($pdo,$scope,$row);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    if($kind==='chat')$scope=vp3_music_catalog_check_scope_v1($pdo,$user,$agentId,(int)$row['origin_conversation_id']);
    return ['check'=>vp3_music_catalog_check_projection_v1($pdo,$scope,$row),'replayed'=>$replayed];
}

function vp3_music_catalog_check_latest_v1(PDO $pdo,array $user,int $agentId,int $conversationId): ?array
{
    try{
        $scope=vp3_music_catalog_check_scope_v1($pdo,$user,$agentId,$conversationId);
        if(!vp3_music_catalog_check_ready_v1($pdo))return null;
        $q=$pdo->prepare("SELECT * FROM music_catalog_review_results_v1 WHERE owner_user_id=? AND agent_id=? AND (kind='api' OR assistant_message_id IS NOT NULL) ORDER BY generation DESC LIMIT 1");
        $q->execute([$scope['owner_user_id'],$agentId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return $row?vp3_music_catalog_check_projection_v1($pdo,$scope,$row):null;
    }catch(Throwable){return null;}
}

/** Conservative transport hint; the registered model plan is still independently validated. */
function vp3_music_catalog_check_request_v1(string $query): bool
{
    if(strlen($query)>24000||!mb_check_encoding($query,'UTF-8'))return false;
    $text=trim(preg_replace('/\s+/u',' ',$query)??'');
    if(preg_match('/\b(?:tutorial|hypothetical|imagine|build|implement|how (?:do|can|would) (?:I|you))\b/iu',$text))return false;
    return preg_match('/\bworkspace\b/iu',$text)===1
        &&preg_match('/\b(?:catalog|metadata|song credits|songwriter|missing (?:credits|artwork|audio|identifiers))\b/iu',$text)===1
        &&preg_match('/\A(?:(?:please|can you|could you|would you)\s+)*(?:show|open|read|review|check|find|list|summarize|what)\b/iu',$text)===1;
}

function vp3_music_catalog_check_plan_v1(array $candidate,string $query=''): array
{
    if(($candidate['operation']??null)!=='music_catalog_review'||($candidate['ids']??null)!==['music.catalog.review']
        ||array_diff(array_keys($candidate),['operation','ids','workspace_id','workspace','filters']))
        throw new InvalidArgumentException('Invalid catalog review plan.');
    $plan=['operation'=>'music_catalog_review','ids'=>['music.catalog.review']];
    if(array_key_exists('workspace_id',$candidate))$plan['workspace_id']=music_analytics_v1_integer($candidate['workspace_id'],1,2147483647);
    if(array_key_exists('workspace',$candidate)){
        $name=$candidate['workspace'];
        if(!is_string($name)||trim($name)===''||mb_strlen($name)>190||!mb_check_encoding($name,'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$name))
            throw new InvalidArgumentException('Choose one exact Music Workspace.');
        $plan['workspace']=trim($name);
        if($query!==''&&!str_contains(mb_strtolower($query),mb_strtolower($plan['workspace'])))
            throw new InvalidArgumentException('The workspace name must come from the current request.');
    }
    if(isset($plan['workspace_id'],$plan['workspace']))throw new InvalidArgumentException('Choose one exact workspace selector.');
    if(!is_array($candidate['filters']??[]))throw new InvalidArgumentException('Choose supported catalog filters.');
    vp3_music_catalog_check_native_v1();
    $plan['filters']=vp3_music_catalog_review_filters_v1($candidate['filters']??[]);
    return $plan;
}

function vp3_music_catalog_check_chat_reference_v1(array $projectionOrMarker): array
{ return vp3_music_catalog_check_marker_v1($projectionOrMarker); }

function vp3_music_catalog_check_chat_blocked_v1(string $operation='read',bool $clarify=false,string $answer=''): array
{
    return ['handled'=>true,'answer'=>$answer!==''?$answer:($clarify?'Choose one exact Music Workspace for the catalog check.':'This private catalog check is unavailable with your current access.'),
        'sources'=>[],'actions'=>[],'music_catalog_check_v1'=>null,
        'tool_receipt'=>vp3_tool_receipt_v1('music.catalog.review',$operation,$clarify?'clarification_required':'blocked')];
}

function vp3_music_catalog_check_chat_tool_v1(array $check,string $operation='read',bool $replayed=false): array
{
    $count=count($check['items']);
    $findings=0;foreach($check['items'] as $item)$findings+=count($item['findings']);
    $answer=$check['workspace']['name'].' catalog check: '.$count.' saved '.($count===1?'item':'items').', '.$findings.' current row-local '.($findings===1?'finding':'findings').'. ';
    if($check['stale'])$answer.=$check['stale_count'].' '.($check['stale_count']===1?'item has':'items have').' changed or become unavailable. ';
    $answer.='Checked '.$check['checked_at'].'. Open catalog review to continue the search or review exact corrections. Duplicate and catalog-wide matching checks require an explicit refresh.';
    return ['handled'=>true,'answer'=>$answer,'sources'=>[],
        'actions'=>[['type'=>'open_review','label'=>$check['actions']['open_review']['label'],'url'=>$check['actions']['open_review']['url']]],
        'music_catalog_check_v1'=>vp3_music_catalog_check_marker_v1($check),'replayed'=>$replayed,
        'tool_receipt'=>vp3_tool_receipt_v1('music.catalog.review',$operation,'read_complete')];
}

function vp3_music_catalog_check_chat_project_v1(PDO $pdo,array $user,int $agentId,int $currentCid,array $marker): array
{
    try{
        $marker=vp3_music_catalog_check_marker_v1($marker);
        if($marker['owner_user_id']!==(int)($user['id']??0)||$marker['agent_id']!==$agentId||$marker['conversation_id']!==$currentCid)
            throw new RuntimeException('Catalog check scope changed.',403);
        return vp3_music_catalog_check_chat_tool_v1(vp3_music_catalog_check_read_v1($pdo,$user,$agentId,$currentCid,$marker['reference'],$marker['result_hash']));
    }catch(Throwable){return vp3_music_catalog_check_chat_blocked_v1();}
}

function vp3_music_catalog_check_chat_execute_v1(PDO $pdo,array $user,array $principal,array $plan,array $context=[]): array
{
    $agent=(int)($principal['agent_id']??0);$cid=(int)($context['conversation_id']??0);$query=$context['query']??null;
    $scope=vp3_music_catalog_check_scope_v1($pdo,$user,$agent,$cid);vp3_music_catalog_check_chat_principal_v1($scope,$principal);
    if(!is_string($query)||trim($query)===''||strlen($query)>24000||($context['query_hash']??null)!==hash('sha256',trim($query))||($context['kind']??null)!=='chat')
        vp3_music_catalog_check_error_v1('invalid_request',422,'A canonical private Chat request is required.');
    if(!vp3_music_catalog_check_ready_v1($pdo))vp3_music_catalog_check_error_v1('upgrade_required',503,'Run Database Upgrade to enable catalog checks.');
    $identity=vp3_music_catalog_check_identity_v1($scope,[],$context);
    if(($prior=vp3_music_catalog_check_request_row_v1($pdo,$identity['request_key']))!==null){
        vp3_music_catalog_check_request_match_v1($prior,$identity);
        $original=vp3_music_catalog_check_scope_v1($pdo,$user,$agent,(int)$prior['origin_conversation_id']);
        return vp3_music_catalog_check_chat_tool_v1(vp3_music_catalog_check_projection_v1($pdo,$original,$prior),'read',true);
    }
    $plan=vp3_music_catalog_check_plan_v1($plan,$query);
    // A model may interpret the review filter, but the current request owns
    // the workspace identity. An ungrounded ID never selects another catalog.
    if(preg_match('/\bworkspaces?\s*(?:ids?\s*)?[:=#]?\s*[0-9]+\s*(?:[,\x2f&]|\b(?:and|or)\b)\s*[0-9]/iu',$query))
        return vp3_music_catalog_check_chat_blocked_v1('check',true,'Choose one exact Music Workspace for this catalog check.');
    preg_match_all('/\bworkspace\s*(?:id\s*)?[:=#]?\s*([0-9]{1,16})(?![\p{L}\p{N}_]|\.[0-9])/iu',$query,$matches);
    $explicitIds=array_values(array_unique($matches[1]??[]));
    if(count($explicitIds)>1)return vp3_music_catalog_check_chat_blocked_v1('check',true,'Choose one exact Music Workspace for this catalog check.');
    if($explicitIds){
        $explicit=$explicitIds[0];
        if(!preg_match('/\A[1-9][0-9]{0,9}\z/D',$explicit)||(float)$explicit>2147483647)
            vp3_music_catalog_check_error_v1('invalid_request',422,'Use a valid workspace identifier.');
        if(isset($plan['workspace_id'])&&$plan['workspace_id']!==(int)$explicit)
            return vp3_music_catalog_check_chat_blocked_v1('check',true,'The workspace selector did not match your request. Choose its exact workspace.');
        unset($plan['workspace']);$plan['workspace_id']=(int)$explicit;
    }else unset($plan['workspace_id']);
    $workspace=$plan['workspace_id']??0;
    if(isset($plan['workspace'])){
        $q=$pdo->prepare('SELECT id,workspace_name FROM artist_workspaces_v181 WHERE LOWER(workspace_name)=LOWER(?) ORDER BY id');
        $q->execute([$plan['workspace']]);$matches=[];
        while(($candidate=$q->fetch(PDO::FETCH_ASSOC))!==false){
            if(mb_strtolower((string)$candidate['workspace_name'])!==mb_strtolower($plan['workspace']))continue;
            try{vp3_music_catalog_check_workspace_v1($pdo,$scope,(int)$candidate['id']);$matches[]=(int)$candidate['id'];}catch(Throwable){}
            if(count($matches)>1)break;
        }
        if(count($matches)!==1)return vp3_music_catalog_check_chat_blocked_v1('check',true,'Choose one exact Music Workspace ID; that name is unavailable or ambiguous.');
        $workspace=$matches[0];
    }
    if($workspace<1)return vp3_music_catalog_check_chat_blocked_v1('check',true);
    $result=vp3_music_catalog_check_check_v1($pdo,$user,$agent,$cid,['workspace_id'=>$workspace,'filters'=>$plan['filters']],$context);
    return vp3_music_catalog_check_chat_tool_v1($result['check'],'check',$result['replayed']);
}


/** One row lock and one callback own both normal persistence and crash recovery. */
function vp3_music_catalog_check_chat_bind_reply_v1(PDO $pdo,array $user,array $principal,int $conversationId,array $toolResult,callable $persistAssistant): array
{
    if($pdo->inTransaction())vp3_music_catalog_check_error_v1('transaction_boundary_required',409,'Bind a check outside an existing transaction.');
    $marker=vp3_music_catalog_check_chat_reference_v1($toolResult);$agent=(int)($principal['agent_id']??0);
    if($marker['owner_user_id']!==(int)($user['id']??0)||$marker['agent_id']!==$agent||$marker['conversation_id']!==$conversationId)vp3_music_catalog_check_error_v1('permission_denied',403,'This check belongs to a different private Chat.');
    $scope=vp3_music_catalog_check_scope_v1($pdo,$user,$agent,$conversationId);vp3_music_catalog_check_chat_principal_v1($scope,$principal);
    vp3_music_catalog_check_begin_v1($pdo);
    try{
        $row=vp3_music_catalog_check_row_v1($pdo,$marker['reference'],true);
        if($row['kind']!=='chat'||(int)$row['origin_conversation_id']!==$conversationId||!hash_equals((string)$row['result_hash'],$marker['result_hash']))vp3_music_catalog_check_error_v1('request_conflict',409,'This check cannot be bound to the selected Chat.');
        $check=vp3_music_catalog_check_projection_v1($pdo,$scope,$row);
        if($row['assistant_message_id']===null){
            $canonical=vp3_music_catalog_check_chat_tool_v1($check,'check');
            $id=$persistAssistant($pdo,$canonical,$conversationId,(int)$row['user_message_id']);
            if(!$pdo->inTransaction())throw new LogicException('The check persistence callback changed its transaction.');
            if(!is_int($id)||$id<1)throw new LogicException('The check persistence callback returned no message.');
            $candidate=$row;$candidate['assistant_message_id']=$id;
            vp3_music_catalog_check_authorize_row_v1($pdo,$scope,$candidate);
            $q=$pdo->prepare('UPDATE music_catalog_review_results_v1 SET assistant_message_id=? WHERE id=? AND assistant_message_id IS NULL');$q->execute([$id,$row['id']]);
            if($q->rowCount()!==1)vp3_music_catalog_check_error_v1('request_conflict',409,'The check was already bound.');
            $row=$candidate;
        }
        vp3_music_catalog_check_projection_v1($pdo,$scope,$row);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $check=vp3_music_catalog_check_projection_v1($pdo,vp3_music_catalog_check_scope_v1($pdo,$user,$agent,$conversationId),$row);
    return ['conversation_id'=>$conversationId,'user_message_id'=>(int)$row['user_message_id'],'assistant_message_id'=>(int)$row['assistant_message_id'],
        'tool_result'=>vp3_music_catalog_check_chat_tool_v1($check,empty($toolResult['replayed'])?'check':'read',!empty($toolResult['replayed']))];
}

function vp3_music_catalog_check_chat_replay_v1(PDO $pdo,array $user,int $agentId,string $requestId,int $requestedConversationId,string $query,?callable $persistAssistant=null): ?array
{
    $key=vp3_music_catalog_check_request_key_v1($requestId);
    if(!vp3_music_catalog_check_ready_v1($pdo))return null;
    $row=vp3_music_catalog_check_request_row_v1($pdo,$key);if(!$row)return null;
    $identity=vp3_music_catalog_check_identity_v1(['owner_user_id'=>(int)($user['id']??0),'agent_id'=>$agentId,'conversation_id'=>(int)$row['origin_conversation_id']],[],
        ['kind'=>'chat','request_id'=>$key,'requested_conversation_id'=>$requestedConversationId,'query_hash'=>hash('sha256',trim($query))]);
    vp3_music_catalog_check_request_match_v1($row,$identity);
    $cid=(int)$row['origin_conversation_id'];$scope=vp3_music_catalog_check_scope_v1($pdo,$user,$agentId,$cid);
    $tool=vp3_music_catalog_check_chat_tool_v1(vp3_music_catalog_check_projection_v1($pdo,$scope,$row),'read',true);
    if($row['assistant_message_id']===null&&$persistAssistant!==null){
        $bound=vp3_music_catalog_check_chat_bind_reply_v1($pdo,$user,$scope['principal'],$cid,$tool,$persistAssistant);
        return ['state'=>'bound','request_key'=>$key]+$bound;
    }
    return ['state'=>$row['assistant_message_id']===null?'unbound':'bound','request_key'=>$key,'conversation_id'=>$cid,
        'user_message_id'=>(int)$row['user_message_id'],'assistant_message_id'=>$row['assistant_message_id']===null?null:(int)$row['assistant_message_id'],'tool_result'=>$tool];
}
