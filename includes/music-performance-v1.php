<?php
declare(strict_types=1);

require_once __DIR__.'/music-performance-report-destination-v1.php';

const VP3_MUSIC_PERFORMANCE_PROTOCOL_V1='vp3_music_performance_v1';
const VP3_MUSIC_PERFORMANCE_REVIEW_MS_V1=600000;

function vp3_music_performance_schema_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install performance storage outside a transaction.',409);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $id=$sqlite?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $text=$sqlite?'TEXT':'LONGTEXT';$tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_performance_results_v1 (
        generation {$id},id CHAR(32) NOT NULL UNIQUE,
        owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,kind VARCHAR(8) NOT NULL,
        request_key CHAR(36) NOT NULL UNIQUE,request_hash CHAR(64) NOT NULL,request_json {$text} NOT NULL,
        requested_conversation_id BIGINT NOT NULL,origin_conversation_id BIGINT NOT NULL,
        user_message_id BIGINT NOT NULL,assistant_message_id BIGINT NULL,query_hash CHAR(64) NOT NULL,
        workspace_id BIGINT NOT NULL,workspace_owner_user_id BIGINT NOT NULL,
        result_hash CHAR(64) NOT NULL,result_json {$text} NOT NULL,compact_json {$text} NOT NULL,
        created_ms BIGINT NOT NULL,review_nonce CHAR(64) NOT NULL,review_expires_ms BIGINT NOT NULL,reviewed_ms BIGINT NULL
    ){$tail}");
    if($sqlite)$pdo->exec('CREATE INDEX IF NOT EXISTS music_performance_last_v1 ON music_performance_results_v1(owner_user_id,agent_id,generation)');
    else{
        $q=$pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');
        $q->execute(['music_performance_results_v1','music_performance_last_v1']);
        if(!$q->fetchColumn())$pdo->exec('CREATE INDEX music_performance_last_v1 ON music_performance_results_v1(owner_user_id,agent_id,generation)');
    }
}

function vp3_music_performance_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT generation,id,owner_user_id,agent_id,kind,request_key,request_hash,request_json,requested_conversation_id,origin_conversation_id,user_message_id,assistant_message_id,query_hash,workspace_id,workspace_owner_user_id,result_hash,result_json,compact_json,created_ms,review_nonce,review_expires_ms,reviewed_ms FROM music_performance_results_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function vp3_music_performance_begin_v1(PDO $pdo): void
{
    if($pdo->inTransaction())vp3_music_performance_error_v1('transaction_boundary_required',409,'Use a separate report transaction.');
    // Fresh authority reads after a callback must observe committed grant and
    // source changes, even on MySQL's default repeatable-read connections.
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
}

function vp3_music_performance_error_v1(string $code,int $status,string $message): never
{ music_analytics_v1_error($code,$status,$message); }

function vp3_music_performance_fields_v1(array $value,array $allowed): void
{ if(array_diff(array_keys($value),$allowed))vp3_music_performance_error_v1('invalid_request',422,'Unexpected report field.'); }

function vp3_music_performance_json_v1(mixed $value): string
{
    if(is_array($value)){
        if(!array_is_list($value))ksort($value,SORT_STRING);
        foreach($value as &$item)if(is_array($item))$item=json_decode(vp3_music_performance_json_v1($item),true,64,JSON_THROW_ON_ERROR);
        unset($item);
    }
    return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}

function vp3_music_performance_decode_v1(string $value): array
{
    if(strlen($value)>262144)vp3_music_performance_error_v1('snapshot_unavailable',409,'This saved report is unavailable.');
    try{$decoded=json_decode($value,true,64,JSON_THROW_ON_ERROR);}catch(JsonException){$decoded=null;}
    if(!is_array($decoded))vp3_music_performance_error_v1('snapshot_unavailable',409,'This saved report is unavailable.');
    return $decoded;
}

function vp3_music_performance_hash_v1(mixed $value): string
{ return hash('sha256',vp3_music_performance_json_v1($value)); }

function vp3_music_performance_request_key_v1(mixed $value): string
{
    if(!is_string($value)||!preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/iD',$value))
        vp3_music_performance_error_v1('invalid_request',422,'Use one valid report request identifier.');
    return strtolower($value);
}

function vp3_music_performance_reference_v1(array $reference): array
{
    vp3_music_performance_fields_v1($reference,['kind','id']);
    if(($reference['kind']??null)!=='snapshot'||!is_string($reference['id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$reference['id']))
        vp3_music_performance_error_v1('invalid_request',422,'Choose an exact saved report.');
    return ['kind'=>'snapshot','id'=>$reference['id']];
}

function vp3_music_performance_scope_v1(PDO $pdo,array $user,int $agentId,int $conversationId): array
{
    require_once __DIR__.'/agent-chat-boundary-v380.php';
    require_once __DIR__.'/user-agent-system-v236.php';
    if(!function_exists('vp3_capability_live_user_v1'))require_once __DIR__.'/agent-capability-chat-v1.php';
    $participant=function_exists('vp3_participant_scope_v1')?vp3_participant_scope_v1():($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']??null);
    if((int)($user['id']??0)<1||$agentId<0||$conversationId<1||$agentId>9007199254740991||$conversationId>9007199254740991||$participant!==null)
        vp3_music_performance_error_v1('permission_denied',403,'Use your current private Agent Chat for workspace reports.');
    try{$agent=vp3_agent_chat_resolve_agent_v380($pdo,$user,$agentId);$principal=vp3_agent_chat_principal_v380($user,$agent);}
    catch(RuntimeException){vp3_music_performance_error_v1('permission_denied',403,'The selected private Agent is unavailable.');}
    $live=vp3_capability_live_user_v1($pdo,$user,$principal,['conversation_id'=>$conversationId],null);
    if(!has_permission('account.access',$live)||!has_permission('chat.access',$live)||!vp3_agent_chat_conversation_v380($pdo,$conversationId,(int)$live['id'],$agent))
        vp3_music_performance_error_v1('permission_denied',403,'Current Chat access does not allow this report.');
    return ['user'=>$live,'principal'=>$principal,'owner_user_id'=>(int)$live['id'],'agent_id'=>$agentId,'conversation_id'=>$conversationId];
}

function vp3_music_performance_permission_v1(PDO $pdo,array $user): bool
{
    try{
        if(!function_exists('music_workspace_resources_v330_can_manage'))require_once __DIR__.'/music-workspace-resources-v330.php';
        $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([(int)($user['id']??0)]);$live=$q->fetch(PDO::FETCH_ASSOC);
        if(!$live||!has_permission('account.access',$live))return false;
        $q=$pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE artist_user_id=? ORDER BY id');$q->execute([(int)$live['id']]);
        while(($id=$q->fetchColumn())!==false)if(music_analytics_v1_can_view($pdo,$live,(int)$id))return true;
        if(user_has_role('admin',$live))$q=$pdo->query('SELECT id FROM artist_workspaces_v181 ORDER BY id');
        elseif(table_exists('artist_team_members')){
            $q=$pdo->prepare("SELECT w.id FROM artist_workspaces_v181 w WHERE EXISTS (SELECT 1 FROM artist_team_members t WHERE t.artist_user_id=w.artist_user_id AND t.member_user_id=? AND t.team_role='manager') ORDER BY w.id");$q->execute([(int)$live['id']]);
        }else return false;
        while(($id=$q->fetchColumn())!==false)if(music_analytics_v1_can_view($pdo,$live,(int)$id))return true;
    }catch(Throwable){}
    return false;
}

function vp3_music_performance_workspace_v1(PDO $pdo,array $scope,int $workspaceId): array
{
    if(!function_exists('music_workspace_resources_v330_can_manage'))require_once __DIR__.'/music-workspace-resources-v330.php';
    if(!music_analytics_v1_can_view($pdo,$scope['user'],$workspaceId))vp3_music_performance_error_v1('workspace_unavailable',403,'Current workspace owner or manager access is required.');
    if($scope['agent_id']>0&&!user_data_policy_can_use_v236($pdo,$scope['principal'],$scope['owner_user_id'],'music_performance',(string)$workspaceId,false))
        vp3_music_performance_error_v1('permission_denied',403,'This Agent is not permitted to use the workspace report.');
    $q=$pdo->prepare('SELECT id,artist_user_id,workspace_name FROM artist_workspaces_v181 WHERE id=?');$q->execute([$workspaceId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||(int)$row['artist_user_id']<1)vp3_music_performance_error_v1('workspace_unavailable',403,'The selected workspace is unavailable.');
    return $row;
}

function vp3_music_performance_request_row_v1(PDO $pdo,string $key,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM music_performance_results_v1 WHERE request_key=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$key]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_music_performance_row_v1(PDO $pdo,array $reference,bool $lock=false): array
{
    $reference=vp3_music_performance_reference_v1($reference);
    $q=$pdo->prepare('SELECT * FROM music_performance_results_v1 WHERE id=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$reference['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)vp3_music_performance_error_v1('snapshot_unavailable',404,'This saved report is unavailable.');
    return $row;
}

function vp3_music_performance_identity_v1(array $scope,array $request,array $context): array
{
    $kind=$context['kind']??null;$cid=$context['requested_conversation_id']??null;
    if(!in_array($kind,['api','chat'],true)||!is_int($cid)||$cid<0||$cid>9007199254740991||($kind==='api'&&$cid!==$scope['conversation_id']))
        vp3_music_performance_error_v1('invalid_request',422,'The original report scope is required.');
    $identity=['kind'=>$kind,'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$scope['agent_id'],'request_key'=>vp3_music_performance_request_key_v1($context['request_id']??null),'requested_conversation_id'=>$cid];
    if($kind==='chat'){
        $hash=$context['query_hash']??null;
        if(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))vp3_music_performance_error_v1('invalid_request',422,'The original Chat request is required.');
        $identity['query_hash']=$hash;
    }else $identity['request']=$request;
    return $identity;
}

function vp3_music_performance_request_match_v1(array $row,array $identity): void
{
    if((int)$row['owner_user_id']!==$identity['owner_user_id']||(int)$row['agent_id']!==$identity['agent_id'])
        vp3_music_performance_error_v1('permission_denied',403,'This report request belongs to another private scope.');
    if(!hash_equals((string)$row['request_hash'],vp3_music_performance_hash_v1($identity)))
        vp3_music_performance_error_v1('request_conflict',409,'This request already belongs to different report content or Chat scope.');
}

function vp3_music_performance_user_turn_v1(PDO $pdo,array $scope,int $messageId,string $queryHash): void
{
    $q=$pdo->prepare('SELECT conversation_id,user_id,role,message FROM chat_messages WHERE id=?');$q->execute([$messageId]);$message=$q->fetch(PDO::FETCH_ASSOC);
    if(!$message||$message['role']!=='user'||(int)$message['conversation_id']!==$scope['conversation_id']||(int)$message['user_id']!==$scope['owner_user_id']
        ||!hash_equals($queryHash,hash('sha256',trim((string)$message['message']))))
        vp3_music_performance_error_v1('request_conflict',409,'The original private Chat request could not be verified.');
}

function vp3_music_performance_metrics_v1(array $values): array
{
    $metrics=[];
    foreach(music_analytics_v1_metrics() as $key=>$unused){
        if(!array_key_exists($key,$values))vp3_music_performance_error_v1('evidence_unavailable',503,'A canonical report metric is unavailable.');
        $value=$values[$key];
        if($key==='completion_percent'){
            if($value!==null&&((!is_int($value)&&!is_float($value))||!is_finite((float)$value)||$value<0||$value>100))vp3_music_performance_error_v1('evidence_unavailable',503,'A canonical completion metric is unavailable.');
        }elseif(!is_int($value)||$value<0||$value>9007199254740991)vp3_music_performance_error_v1('evidence_unavailable',503,'A canonical report count is unavailable.');
        $metrics[$key]=$value;
    }
    return $metrics;
}

/** Labels come from the exact authorized catalog selectors, including empty reports. */
function vp3_music_performance_selection_labels_v1(PDO $pdo,int $workspace,array $selectors): array
{
    $labels=['recording'=>null,'album'=>null,'site'=>null];
    if(($selectors['recording_id']??'')!==''){
        $q=$pdo->prepare('SELECT c.title FROM music_recordings_v1 m JOIN artist_catalog_tracks_v181 c ON c.id=m.catalog_track_id AND c.workspace_id=m.workspace_id WHERE m.workspace_id=? AND m.recording_id=?');
        $q->execute([$workspace,$selectors['recording_id']]);$value=$q->fetchColumn();
        if($value===false)vp3_music_performance_error_v1('source_unavailable',404,'The selected recording is unavailable.');
        $labels['recording']=music_analytics_v1_text($value);
    }
    foreach(['album'=>['artist_catalog_albums_v181','id','album_id','title'],'site'=>['music_provider_sites_v1','site_id','site_id','label']] as $key=>[$table,$column,$selector,$label]){
        if(empty($selectors[$selector]))continue;
        $q=$pdo->prepare('SELECT '.$label.' FROM '.$table.' WHERE workspace_id=? AND '.$column.'=?');$q->execute([$workspace,$selectors[$selector]]);$value=$q->fetchColumn();
        if($value===false)vp3_music_performance_error_v1('source_unavailable',404,'A selected report source is unavailable.');
        $labels[$key]=music_analytics_v1_text($value);
    }
    return $labels;
}

function vp3_music_performance_dependencies_v1(PDO $pdo,array $data): array
{
    $records=[];$albums=[];$sites=[];$workspace=$data['workspace']['id'];
    foreach($data['ranking']['items'] as $item){$records[$item['recording_id']]=$item['catalog_track_id'];if($item['album_id'])$albums[]=$item['album_id'];}
    $s=$data['selectors'];
    if(($s['recording_id']??'')!==''&&!isset($records[$s['recording_id']])){
        $q=$pdo->prepare('SELECT catalog_track_id FROM music_recordings_v1 WHERE workspace_id=? AND recording_id=?');$q->execute([$workspace,$s['recording_id']]);$id=$q->fetchColumn();
        if($id===false)vp3_music_performance_error_v1('selector_unavailable',404,'The selected recording is unavailable.');$records[$s['recording_id']]=(int)$id;
    }
    if(($s['album_id']??0)>0)$albums[]=$s['album_id'];if(($s['site_id']??'')!=='')$sites[]=$s['site_id'];
    ksort($records,SORT_STRING);$albums=array_values(array_unique($albums));sort($albums,SORT_NUMERIC);sort($sites,SORT_STRING);
    return ['recordings'=>$records,'albums'=>$albums,'sites'=>$sites];
}

function vp3_music_performance_dependencies_check_v1(PDO $pdo,int $workspace,array $dependencies): void
{
    $records=$dependencies['recordings']??null;$albums=$dependencies['albums']??null;$sites=$dependencies['sites']??null;
    if(!is_array($records)||count($records)>21||!is_array($albums)||count($albums)>21||!is_array($sites)||count($sites)>1)vp3_music_performance_error_v1('snapshot_unavailable',409,'Report associations are unavailable.');
    foreach($records as $recording=>$catalog){
        $q=$pdo->prepare('SELECT m.recording_id FROM music_recordings_v1 m JOIN artist_catalog_tracks_v181 c ON c.id=m.catalog_track_id AND c.workspace_id=m.workspace_id WHERE m.workspace_id=? AND m.recording_id=? AND c.id=?');$q->execute([$workspace,$recording,$catalog]);
        if(!$q->fetchColumn())vp3_music_performance_error_v1('source_unavailable',404,'A report recording is no longer associated with this workspace.');
    }
    foreach(['artist_catalog_albums_v181'=>['id',$albums],'music_provider_sites_v1'=>['site_id',$sites]] as $table=>[$column,$ids])foreach($ids as $id){
        $q=$pdo->prepare('SELECT '.$column.' FROM '.$table.' WHERE workspace_id=? AND '.$column.'=?');$q->execute([$workspace,$id]);
        if(!$q->fetchColumn())vp3_music_performance_error_v1('source_unavailable',404,'A selected report source is unavailable.');
    }
}

function vp3_music_performance_marker_v1(array $projection): array
{
    if(isset($projection['performance']))$projection=$projection['performance'];
    if(isset($projection['music_performance_v1']))$projection=$projection['music_performance_v1'];
    foreach(['owner_user_id','agent_id','conversation_id'] as $key)if(!is_int($projection[$key]??null)||$projection[$key]<($key==='agent_id'?0:1)||$projection[$key]>9007199254740991)vp3_music_performance_error_v1('invalid_request',422,'Invalid saved report scope.');
    if(($projection['protocol']??null)!==VP3_MUSIC_PERFORMANCE_PROTOCOL_V1||!is_string($projection['result_hash']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$projection['result_hash'])||!is_array($projection['reference']??null))vp3_music_performance_error_v1('invalid_request',422,'Invalid saved report reference.');
    return ['protocol'=>VP3_MUSIC_PERFORMANCE_PROTOCOL_V1,'owner_user_id'=>$projection['owner_user_id'],'agent_id'=>$projection['agent_id'],'conversation_id'=>$projection['conversation_id'],'reference'=>vp3_music_performance_reference_v1($projection['reference']),'result_hash'=>$projection['result_hash']];
}

function vp3_music_performance_bound_message_v1(PDO $pdo,array $row): void
{
    if($row['kind']!=='chat'||$row['assistant_message_id']===null)return;
    $q=$pdo->prepare('SELECT conversation_id,role,context_json FROM chat_messages WHERE id=?');$q->execute([(int)$row['assistant_message_id']]);$message=$q->fetch(PDO::FETCH_ASSOC);
    if(!$message||$message['role']!=='assistant'||(int)$message['conversation_id']!==(int)$row['origin_conversation_id'])vp3_music_performance_error_v1('snapshot_unavailable',404,'The original report message is unavailable.');
    $context=vp3_music_performance_decode_v1((string)$message['context_json']);$marker=$context['music_performance_v1']??null;
    $expected=['protocol'=>VP3_MUSIC_PERFORMANCE_PROTOCOL_V1,'owner_user_id'=>(int)$row['owner_user_id'],'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['origin_conversation_id'],'reference'=>['kind'=>'snapshot','id'=>$row['id']],'result_hash'=>$row['result_hash']];
    if(!is_array($marker)||vp3_music_performance_json_v1(vp3_music_performance_marker_v1($marker))!==vp3_music_performance_json_v1($expected))vp3_music_performance_error_v1('snapshot_unavailable',409,'The original report message binding changed.');
}

function vp3_music_performance_authorize_row_v1(PDO $pdo,array $scope,array $row): array
{
    if((int)$row['owner_user_id']!==$scope['owner_user_id']||(int)$row['agent_id']!==$scope['agent_id'])vp3_music_performance_error_v1('snapshot_unavailable',404,'This report is unavailable in the selected private scope.');
    $origin=vp3_music_performance_scope_v1($pdo,$scope['user'],$scope['agent_id'],(int)$row['origin_conversation_id']);
    $workspace=vp3_music_performance_workspace_v1($pdo,$origin,(int)$row['workspace_id']);
    if((int)$workspace['artist_user_id']!==(int)$row['workspace_owner_user_id'])vp3_music_performance_error_v1('workspace_unavailable',403,'The workspace ownership changed. Request a fresh report.');
    if($row['kind']==='chat')vp3_music_performance_user_turn_v1($pdo,$origin,(int)$row['user_message_id'],(string)$row['query_hash']);
    elseif($row['kind']!=='api'||(int)$row['user_message_id']!==0)vp3_music_performance_error_v1('snapshot_unavailable',409,'The saved report origin is invalid.');
    $saved=vp3_music_performance_decode_v1((string)$row['result_json']);
    if(!hash_equals((string)$row['result_hash'],vp3_music_performance_hash_v1($saved)))vp3_music_performance_error_v1('snapshot_unavailable',409,'The saved report content changed.');
    $binding=['owner_user_id'=>(int)$row['owner_user_id'],'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['origin_conversation_id'],'user_message_id'=>(int)$row['user_message_id'],'workspace_id'=>(int)$row['workspace_id'],'workspace_owner_user_id'=>(int)$row['workspace_owner_user_id'],'kind'=>$row['kind']];
    if(vp3_music_performance_json_v1($saved['binding']??null)!==vp3_music_performance_json_v1($binding)||!is_array($saved['data']??null)||!is_array($saved['dependencies']??null))vp3_music_performance_error_v1('snapshot_unavailable',409,'The report source binding changed.');
    $request=vp3_music_performance_decode_v1((string)$row['request_json']);
    if(vp3_music_performance_json_v1($request)!==vp3_music_performance_json_v1(['view'=>$saved['data']['view']??null,'selectors'=>$saved['data']['selectors']??null]))vp3_music_performance_error_v1('snapshot_unavailable',409,'The saved report selectors changed.');
    $identity=vp3_music_performance_identity_v1($origin,$request,['kind'=>$row['kind'],'request_id'=>$row['request_key'],'requested_conversation_id'=>(int)$row['requested_conversation_id'],'query_hash'=>$row['query_hash']]);
    vp3_music_performance_request_match_v1($row,$identity);
    vp3_music_performance_dependencies_check_v1($pdo,(int)$row['workspace_id'],$saved['dependencies']);
    vp3_music_performance_bound_message_v1($pdo,$row);
    return $saved;
}

function vp3_music_performance_projection_v1(PDO $pdo,array $scope,array $row): array
{
    $saved=vp3_music_performance_authorize_row_v1($pdo,$scope,$row);$data=$saved['data'];
    $result=['protocol'=>VP3_MUSIC_PERFORMANCE_PROTOCOL_V1,'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id'],
        'origin'=>['conversation_id'=>(int)$row['origin_conversation_id'],'message_id'=>$row['assistant_message_id']===null?null:(int)$row['assistant_message_id']],
        'reference'=>['kind'=>'snapshot','id'=>$row['id']],'result_hash'=>$row['result_hash']]+$data;
    $result['actions']=[['type'=>'open_report','label'=>'Open report','url'=>vp3_music_performance_destination_href_v1($data['view'],$data['selectors'])],['type'=>'refresh','label'=>'Refresh','view'=>$data['view'],'selectors'=>$data['selectors']]];
    vp3_music_performance_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id']);
    vp3_music_performance_authorize_row_v1($pdo,$scope,$row);
    return $result;
}

function vp3_music_performance_proof_v1(array $row,?int $nowMs=null): ?array
{
    $nowMs??=(int)floor(microtime(true)*1000);
    if($nowMs>=(int)$row['review_expires_ms'])return null;
    $payload=['id'=>$row['id'],'hash'=>$row['result_hash'],'owner'=>(int)$row['owner_user_id'],'agent'=>(int)$row['agent_id'],
        'cid'=>(int)$row['origin_conversation_id'],'request'=>$row['request_key'],'generation'=>(string)$row['generation'],'expires'=>(int)$row['review_expires_ms']];
    return ['reference'=>['kind'=>'snapshot','id'=>$row['id']],'result_hash'=>$row['result_hash'],
        'token'=>hash_hmac('sha256',vp3_music_performance_json_v1($payload),(string)$row['review_nonce']),
        'expires_at'=>gmdate('c',intdiv((int)$row['review_expires_ms'],1000)),'generation'=>(string)$row['generation']];
}

function vp3_music_performance_read_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $reference,string $resultHash): array
{
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$resultHash))vp3_music_performance_error_v1('invalid_request',422,'Choose a valid report result.');
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
    if(!vp3_music_performance_ready_v1($pdo))vp3_music_performance_error_v1('upgrade_required',503,'Install the workspace performance upgrade before opening reports.');
    $row=vp3_music_performance_row_v1($pdo,$reference);
    if(!hash_equals((string)$row['result_hash'],$resultHash))vp3_music_performance_error_v1('snapshot_unavailable',409,'The report reference does not match its saved result.');
    return vp3_music_performance_projection_v1($pdo,$scope,$row);
}

function vp3_music_performance_report_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $request,array $context=[]): array
{
    if($pdo->inTransaction())vp3_music_performance_error_v1('transaction_boundary_required',409,'Open this report outside an existing transaction.');
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
    if(!vp3_music_performance_ready_v1($pdo))vp3_music_performance_error_v1('upgrade_required',503,'Install the workspace performance upgrade before requesting reports.');
    $now=$context['now_ms']??(int)floor(microtime(true)*1000);
    if(!is_int($now)||$now<1||$now>9007199254740991)throw new LogicException('Invalid performance clock.');
    $kind=$context['kind']??null;
    // A Chat retry is identified by its frozen original request, before another
    // model plan or relative period can change the intended report.
    if($kind==='api'){
        vp3_music_performance_fields_v1($request,['view','selectors']);
        if(!is_string($request['view']??null)||!is_array($request['selectors']??null))vp3_music_performance_error_v1('invalid_request',422,'Choose a supported report.');
        $request=['view'=>$request['view'],'selectors'=>vp3_music_performance_selectors_v1($request['view'],$request['selectors'],$now)];
    }
    $identity=vp3_music_performance_identity_v1($scope,$request,$context);$key=$identity['request_key'];
    $existing=vp3_music_performance_request_row_v1($pdo,$key);
    if($existing){
        vp3_music_performance_request_match_v1($existing,$identity);
        $current=$kind==='chat'?vp3_music_performance_scope_v1($pdo,$user,$agentId,(int)$existing['origin_conversation_id']):$scope;
        $result=['performance'=>vp3_music_performance_projection_v1($pdo,$current,$existing),'replayed'=>true];
        if(($proof=vp3_music_performance_proof_v1($existing))!==null)$result['music_performance_review_v1']=$proof;
        return $result;
    }
    vp3_music_performance_fields_v1($request,['view','selectors']);
    if(!is_string($request['view']??null)||!is_array($request['selectors']??null))vp3_music_performance_error_v1('invalid_request',422,'Choose a supported report.');
    $view=$request['view'];$selectors=vp3_music_performance_selectors_v1($view,$request['selectors'],$now);$request=['view'=>$view,'selectors'=>$selectors];
    if($kind==='chat'&&$identity['requested_conversation_id']>0&&$identity['requested_conversation_id']!==$conversationId)vp3_music_performance_error_v1('request_conflict',409,'The original positive Chat must match the saved request.');
    $message=$context['chat_user_message_id']??0;
    if(!is_int($message)||($kind==='chat'&&$message<1)||($kind==='api'&&$message!==0))vp3_music_performance_error_v1('invalid_request',422,'The report origin is invalid.');
    if($kind==='chat')vp3_music_performance_user_turn_v1($pdo,$scope,$message,$identity['query_hash']);
    $workspace=vp3_music_performance_workspace_v1($pdo,$scope,$selectors['workspace_id']);
    $input=vp3_music_performance_report_input_v1($view,$selectors);
    $raw=$view==='dated'?music_analytics_v1_report($pdo,$scope['user'],$input,['now_ms'=>$now]):music_listening_totals_v1_report($pdo,$scope['user'],$input,['now_ms'=>$now]);
    $rows=$view==='dated'?$raw['tracks']:$raw['groups']['rows'];$items=[];
    foreach($rows as $item){
        $metrics=$view==='dated'?$item:$item['metrics'];
        $items[]=['recording_id'=>(string)$item['recording_id'],'catalog_track_id'=>(int)$item['catalog_track_id'],'title'=>(string)$item['title'],
            'album_id'=>$view==='dated'&&isset($item['album_id'])?(int)$item['album_id']:null,
            'album_title'=>$view==='dated'&&isset($item['album_title'])?(string)$item['album_title']:null,'metrics'=>vp3_music_performance_metrics_v1($metrics)];
    }
    if(count($items)>20)vp3_music_performance_error_v1('evidence_unavailable',503,'The report exceeds its presentation bound.');
    $pagination=$view==='dated'?$raw['pagination']['tracks']:array_intersect_key($raw['groups'],array_flip(['total','offset','limit','has_more']));
    $data=['workspace'=>['id'=>$selectors['workspace_id'],'name'=>music_analytics_v1_text($workspace['workspace_name'])],'view'=>$view,
        'snapshot_at'=>$view==='dated'?$raw['generated_at']:$raw['snapshot_at'],'period'=>$view==='dated'?$raw['period']:null,'selectors'=>$selectors,
        'selection_labels'=>vp3_music_performance_selection_labels_v1($pdo,$selectors['workspace_id'],$selectors),
        'summary'=>vp3_music_performance_metrics_v1($raw['summary']),'ranking'=>['metric'=>$view==='dated'?'listening_ms':'qualified_plays','items'=>$items,'pagination'=>$pagination],
        'coverage'=>$raw['coverage'],'availability'=>$raw['availability'],'history'=>$view==='totals'?$raw['history']:null];
    $binding=['owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$agentId,'conversation_id'=>$conversationId,'user_message_id'=>$message,
        'workspace_id'=>$selectors['workspace_id'],'workspace_owner_user_id'=>(int)$workspace['artist_user_id'],'kind'=>$kind];
    $saved=['binding'=>$binding,'data'=>$data,'dependencies'=>vp3_music_performance_dependencies_v1($pdo,$data)];
    $json=vp3_music_performance_json_v1($saved);
    if(strlen($json)>262144)vp3_music_performance_error_v1('report_window_too_large',422,'Choose a smaller report.');
    $compact=$data;unset($compact['ranking']);
    $id=bin2hex(random_bytes(16));$created=(int)floor(microtime(true)*1000);$nonce=bin2hex(random_bytes(32));
    vp3_music_performance_begin_v1($pdo);
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare('SELECT id FROM users WHERE id=?'.$lock);$q->execute([$scope['owner_user_id']]);if(!$q->fetchColumn())vp3_music_performance_error_v1('permission_denied',403,'Account access changed.');
        $existing=vp3_music_performance_request_row_v1($pdo,$key,true);
        if($existing){vp3_music_performance_request_match_v1($existing,$identity);$pdo->commit();$row=$existing;$replayed=true;}
        else{
            $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
            $current=vp3_music_performance_workspace_v1($pdo,$scope,$selectors['workspace_id']);
            if((int)$current['artist_user_id']!==$binding['workspace_owner_user_id'])vp3_music_performance_error_v1('workspace_unavailable',403,'Workspace ownership changed during the report.');
            if($kind==='chat')vp3_music_performance_user_turn_v1($pdo,$scope,$message,$identity['query_hash']);
            vp3_music_performance_dependencies_check_v1($pdo,$selectors['workspace_id'],$saved['dependencies']);
            $pdo->prepare('INSERT INTO music_performance_results_v1 (id,owner_user_id,agent_id,kind,request_key,request_hash,request_json,requested_conversation_id,origin_conversation_id,user_message_id,assistant_message_id,query_hash,workspace_id,workspace_owner_user_id,result_hash,result_json,compact_json,created_ms,review_nonce,review_expires_ms,reviewed_ms) VALUES (?,?,?,?,?,?,?,?,?,?,NULL,?,?,?,?,?,?,?,?,?,NULL)')
                ->execute([$id,$scope['owner_user_id'],$agentId,$kind,$key,vp3_music_performance_hash_v1($identity),vp3_music_performance_json_v1($request),$identity['requested_conversation_id'],$conversationId,$message,$identity['query_hash']??'',
                    $selectors['workspace_id'],$binding['workspace_owner_user_id'],hash('sha256',$json),$json,vp3_music_performance_json_v1($compact),$created,$nonce,$created+VP3_MUSIC_PERFORMANCE_REVIEW_MS_V1]);
            $row=vp3_music_performance_request_row_v1($pdo,$key);$pdo->commit();$replayed=false;
        }
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    if($kind==='chat')$scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,(int)$row['origin_conversation_id']);
    $result=['performance'=>vp3_music_performance_projection_v1($pdo,$scope,$row),'replayed'=>$replayed];
    if(($proof=vp3_music_performance_proof_v1($row))!==null)$result['music_performance_review_v1']=$proof;
    return $result;
}

function vp3_music_performance_review_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $reference,string $resultHash,string $token,string $generation): array
{
    if($pdo->inTransaction())vp3_music_performance_error_v1('transaction_boundary_required',409,'Acknowledge the report outside an existing transaction.');
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$token)||!preg_match('/\A[1-9][0-9]{0,19}\z/D',$generation))vp3_music_performance_error_v1('invalid_request',422,'Use the original live report acknowledgment.');
    vp3_music_performance_read_v1($pdo,$user,$agentId,$conversationId,$reference,$resultHash);
    vp3_music_performance_begin_v1($pdo);
    try{
        $row=vp3_music_performance_row_v1($pdo,$reference,true);$scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
        vp3_music_performance_authorize_row_v1($pdo,$scope,$row);
        if((int)$row['origin_conversation_id']!==$conversationId||!hash_equals((string)$row['generation'],$generation)||!hash_equals((string)$row['result_hash'],$resultHash))vp3_music_performance_error_v1('request_conflict',409,'This acknowledgment belongs to a different report scope.');
        $proof=vp3_music_performance_proof_v1($row,0);
        if(!$proof||!hash_equals($proof['token'],$token))vp3_music_performance_error_v1('permission_denied',403,'The live report acknowledgment could not be verified.');
        $replayed=$row['reviewed_ms']!==null;$now=(int)floor(microtime(true)*1000);
        if(!$replayed){
            if($now>=(int)$row['review_expires_ms'])vp3_music_performance_error_v1('review_expired',409,'Refresh the report to obtain a new live acknowledgment.');
            $pdo->prepare('UPDATE music_performance_results_v1 SET reviewed_ms=? WHERE id=? AND reviewed_ms IS NULL')->execute([$now,$row['id']]);$row['reviewed_ms']=$now;
        }
        vp3_music_performance_authorize_row_v1($pdo,$scope,$row);$pdo->commit();
        return ['reference'=>$reference,'result_hash'=>$resultHash,'reviewed_at'=>gmdate('c',intdiv((int)$row['reviewed_ms'],1000)),'replayed'=>$replayed,'generation'=>$generation];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function vp3_music_performance_latest_reviewed_v1(PDO $pdo,array $user,int $agentId,int $conversationId): ?array
{
    try{
        $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);if(!vp3_music_performance_ready_v1($pdo))return null;
        $q=$pdo->prepare('SELECT * FROM music_performance_results_v1 WHERE owner_user_id=? AND agent_id=? AND reviewed_ms IS NOT NULL ORDER BY generation DESC LIMIT 1');$q->execute([$scope['owner_user_id'],$agentId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)return null;
        $full=vp3_music_performance_projection_v1($pdo,$scope,$row);$compact=vp3_music_performance_decode_v1((string)$row['compact_json']);
        $expected=vp3_music_performance_decode_v1((string)$row['result_json'])['data'];unset($expected['ranking']);
        if(vp3_music_performance_json_v1($compact)!==vp3_music_performance_json_v1($expected))return null;
        unset($full['ranking']);return $full;
    }catch(Throwable){return null;}
}

function vp3_music_performance_replay_proof_v1(PDO $pdo,array $user,int $agentId,int $currentConversationId,array $reference,string $resultHash,string $originalRequestKey,int $originalRequestedConversationId,int $originalUserMessageId): ?array
{
    vp3_music_performance_read_v1($pdo,$user,$agentId,$currentConversationId,$reference,$resultHash);
    $row=vp3_music_performance_row_v1($pdo,$reference);
    if($row['kind']!=='chat'||!hash_equals((string)$row['request_key'],vp3_music_performance_request_key_v1($originalRequestKey))
        ||(int)$row['requested_conversation_id']!==$originalRequestedConversationId||(int)$row['user_message_id']!==$originalUserMessageId||(int)$row['origin_conversation_id']!==$currentConversationId)
        vp3_music_performance_error_v1('request_conflict',409,'The original report request binding changed.');
    return vp3_music_performance_proof_v1($row);
}
