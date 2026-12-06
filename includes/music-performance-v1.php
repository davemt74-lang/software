<?php
declare(strict_types=1);

require_once __DIR__.'/music-listening-totals-v1.php';
require_once __DIR__.'/music-performance-report-destination-v1.php';

const VP3_MUSIC_PERFORMANCE_PROTOCOL_V1='vp3_music_performance_v1';

final class MusicPerformanceUpgradeRequiredV1 extends RuntimeException
{
    public function __construct(){parent::__construct('Run Database Upgrade to enable music performance reports in Chat.',503);}
}

/** Saved report evidence, never another listening ledger. Explicit upgrade only. */
function vp3_music_performance_schema_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install music performance outside a transaction.',409);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $sequence=$sqlite?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $text=$sqlite?'TEXT':'LONGTEXT';$tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_performance_snapshots_v1 (
        sequence_id {$sequence},id CHAR(32) NOT NULL UNIQUE,
        owner_user_id INT UNSIGNED NOT NULL,agent_id BIGINT UNSIGNED NOT NULL,conversation_id BIGINT UNSIGNED NOT NULL,
        request_key CHAR(64) NOT NULL,request_hash CHAR(64) NOT NULL,request_json {$text} NOT NULL,
        origin_kind VARCHAR(8) NOT NULL,requested_conversation_id BIGINT UNSIGNED NOT NULL,
        query_hash CHAR(64) NOT NULL,user_message_id BIGINT UNSIGNED NOT NULL,assistant_message_id BIGINT UNSIGNED NULL,
        workspace_id BIGINT UNSIGNED NOT NULL,result_json {$text} NOT NULL,result_hash CHAR(64) NOT NULL,
        created_ms BIGINT NOT NULL,review_nonce CHAR(64) NOT NULL,review_expires_at BIGINT NOT NULL,reviewed_at BIGINT NULL,
        UNIQUE(owner_user_id,request_key),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ){$tail}");
    $index='music_performance_reviewed_v1';
    if($sqlite)$pdo->exec('CREATE INDEX IF NOT EXISTS '.$index.' ON music_performance_snapshots_v1(owner_user_id,agent_id,reviewed_at,sequence_id)');
    else{
        $q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');
        $q->execute(['music_performance_snapshots_v1',$index]);
        if(!$q->fetchColumn())$pdo->exec('CREATE INDEX '.$index.' ON music_performance_snapshots_v1(owner_user_id,agent_id,reviewed_at,sequence_id)');
    }
}

function vp3_music_performance_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT sequence_id,id,owner_user_id,agent_id,conversation_id,request_key,request_hash,request_json,origin_kind,requested_conversation_id,query_hash,user_message_id,assistant_message_id,workspace_id,result_json,result_hash,created_ms,review_nonce,review_expires_at,reviewed_at FROM music_performance_snapshots_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function vp3_music_performance_fields_v1(array $value,array $allowed): void
{if(array_diff(array_keys($value),$allowed))throw new RuntimeException('Unexpected music performance selector.',422);}

function vp3_music_performance_json_v1(mixed $raw): array
{
    if(!is_string($raw)||strlen($raw)>262144)throw new RuntimeException('Saved performance evidence is unavailable.',409);
    try{$value=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('Saved performance evidence is unavailable.',409);}
    if(!is_array($value))throw new RuntimeException('Saved performance evidence is unavailable.',409);return $value;
}

function vp3_music_performance_encode_v1(mixed $value): string
{
    $sort=static function(mixed $value)use(&$sort):mixed{if(!is_array($value))return $value;if(!array_is_list($value))ksort($value,SORT_STRING);return array_map($sort,$value);};
    return json_encode($sort($value),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
}

function vp3_music_performance_hash_v1(mixed $value): string
{return hash('sha256',vp3_music_performance_encode_v1($value));}

function vp3_music_performance_lock_v1(PDO $pdo): string
{return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';}

/** Mutation guards observe commits made after an earlier callback/read. The
 * analytics pair keeps its separate consistent, read-only snapshot below. */
function vp3_music_performance_begin_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Start the report operation outside an existing transaction.',409);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
}

function vp3_music_performance_scope_v1(PDO $pdo,array $user,int $agentId,int $conversationId,bool $lock=false): array
{
    if($agentId<0||$conversationId<1||(int)($user['id']??0)<1||(function_exists('db')&&db()!==$pdo)
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))throw new RuntimeException('Use your private Agent Chat for artist reports.',403);
    if(function_exists('current_user')){$viewer=current_user();if(!$viewer||(int)$viewer['id']!==(int)$user['id'])throw new RuntimeException('Your account changed.',403);}
    if($lock){
        if(!$pdo->inTransaction())throw new LogicException('A performance mutation requires its transaction.');
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->prepare('UPDATE users SET id=id WHERE id=? AND is_active=1')->execute([(int)$user['id']]);
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.vp3_music_performance_lock_v1($pdo));$q->execute([(int)$user['id']]);
        if(!$q->fetchColumn())throw new RuntimeException('Account access changed.',403);
        if($agentId>0){$q=$pdo->prepare('SELECT id FROM user_agents WHERE id=? AND owner_user_id=? AND is_active=1'.vp3_music_performance_lock_v1($pdo));$q->execute([$agentId,(int)$user['id']]);if(!$q->fetchColumn())throw new RuntimeException('Agent access changed.',403);}
    }
    // Capability discovery and schema installation do not enter a Chat. Load
    // its boundary only when an actual performance operation needs that scope.
    require_once __DIR__.'/agent-chat-boundary-v380.php';
    require_once __DIR__.'/agent-capability-chat-v1.php';
    try{$agent=vp3_agent_chat_resolve_agent_v380($pdo,$user,$agentId);$principal=vp3_agent_chat_principal_v380($user,$agent);
        $live=vp3_capability_live_user_v1($pdo,$user,$principal,['conversation_id'=>$conversationId],null);}
    catch(RuntimeException $error){if($error instanceof PDOException)throw $error;throw new RuntimeException('The selected Agent is unavailable.',403,$error);}
    if(!has_permission('account.access',$live)||!has_permission('chat.access',$live)||!vp3_agent_chat_conversation_v380($pdo,$conversationId,(int)$live['id'],$agent,$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'))
        throw new RuntimeException('Performance Chat access changed.',403);
    return ['owner_user_id'=>(int)$live['id'],'agent_id'=>$agentId,'conversation_id'=>$conversationId,'user'=>$live,'principal'=>$principal];
}

/** Workspace membership and the owner's named-Agent data choice are distinct. */
function vp3_music_performance_workspace_v1(PDO $pdo,array $scope,int $workspaceId): array
{
    if(!music_analytics_v1_can_view($pdo,$scope['user'],$workspaceId))throw new RuntimeException('Current workspace management permission is required.',403);
    if($scope['agent_id']>0&&!user_data_policy_can_use_v236($pdo,$scope['principal'],$scope['owner_user_id'],'music_performance',(string)$workspaceId,false))
        throw new RuntimeException('This Agent cannot read the selected workspace performance.',403);
    $q=$pdo->prepare('SELECT id,artist_user_id,workspace_name FROM artist_workspaces_v181 WHERE id=?');$q->execute([$workspaceId]);$workspace=$q->fetch(PDO::FETCH_ASSOC);
    if(!$workspace||(int)$workspace['artist_user_id']<1)throw new RuntimeException('The workspace is unavailable.',403);
    return $workspace;
}

/** Bounded source identities captured inside the same snapshot as both periods.
 * This is private provenance, never a second listening ledger or public DTO. */
function vp3_music_performance_source_capture_v1(PDO $pdo,array $normalized,array $current): array
{
    if(!$pdo->inTransaction())throw new LogicException('Capture source identities with the analytics snapshot.');
    $selectors=$normalized['selectors'];$wid=$selectors['workspace_id'];
    $q=$pdo->prepare('SELECT artist_user_id FROM artist_workspaces_v181 WHERE id=?');$q->execute([$wid]);$owner=(int)$q->fetchColumn();
    if($owner<1)throw new RuntimeException('The workspace is unavailable.',403);
    $rows=$normalized['view']==='dated'?$current['tracks']:$current['groups']['rows'];
    if(count($rows)>20)throw new LogicException('The performance ranking exceeded its bound.');
    $records=[];$albums=[];$sites=[];$labels=['recording'=>null,'album'=>null,'site'=>null];
    foreach($rows as $row){$records[$row['recording_id']]=(int)$row['catalog_track_id'];if(!empty($row['album_id']))$albums[(int)$row['album_id']]=true;}
    if(($selectors['recording_id']??'')!=='')$records[$selectors['recording_id']]=$records[$selectors['recording_id']]??null;
    if(($selectors['album_id']??0)>0)$albums[$selectors['album_id']]=true;
    foreach($current['sites']??[] as $site)$sites[$site['site_id']]=true;
    if(($selectors['site_id']??'')!=='')$sites[$selectors['site_id']]=true;
    if(count($records)>21||count($albums)>21||count($sites)>100)throw new RuntimeException('Report source evidence exceeds its bound.',422);
    foreach($records as $rid=>$catalog){
        $q=$pdo->prepare('SELECT m.catalog_track_id,m.source_track_id,c.source_track_id AS catalog_source,c.album_id,c.title FROM music_recordings_v1 m JOIN artist_catalog_tracks_v181 c ON c.id=m.catalog_track_id AND c.workspace_id=m.workspace_id WHERE m.workspace_id=? AND m.recording_id=?');$q->execute([$wid,$rid]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||($catalog!==null&&(int)$row['catalog_track_id']!==$catalog)||(int)$row['source_track_id']!==(int)$row['catalog_source'])throw new RuntimeException('A report recording association changed. Request a fresh report.',404);
        $source=(int)$row['source_track_id'];$album=(int)$row['album_id'];
        if($source>0){$q=$pdo->prepare('SELECT id FROM tracks WHERE id=? AND workspace_id=?');$q->execute([$source,$wid]);if(!$q->fetchColumn())throw new RuntimeException('A report Player source association changed. Request a fresh report.',404);}
        $records[$rid]=['album_id'=>$album,'catalog_track_id'=>(int)$row['catalog_track_id'],'source_track_id'=>$source];
        if($album>0)$albums[$album]=true;
        if(($selectors['recording_id']??'')===$rid)$labels['recording']=music_analytics_v1_text($row['title']);
    }
    if(count($albums)>21)throw new RuntimeException('Report source evidence exceeds its bound.',422);
    foreach($albums as $album=>$_){
        $q=$pdo->prepare('SELECT title FROM artist_catalog_albums_v181 WHERE workspace_id=? AND id=?');$q->execute([$wid,$album]);$title=$q->fetchColumn();
        if(!is_string($title))throw new RuntimeException('A report album association changed. Request a fresh report.',404);
        if(($selectors['album_id']??0)===$album)$labels['album']=music_analytics_v1_text($title);
    }
    foreach($sites as $site=>$_){
        $q=$pdo->prepare('SELECT origin,label FROM music_provider_sites_v1 WHERE workspace_id=? AND site_id=?');$q->execute([$wid,$site]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new RuntimeException('A report site association changed. Request a fresh report.',404);
        $sites[$site]=hash('sha256',(string)$row['origin']);
        if(($selectors['site_id']??'')===$site)$labels['site']=music_analytics_v1_text($row['label'],120);
    }
    ksort($records,SORT_STRING);ksort($albums,SORT_NUMERIC);ksort($sites,SORT_STRING);
    return ['binding'=>['version'=>1,'workspace_owner_user_id'=>$owner,'recordings'=>$records,'albums'=>array_keys($albums),'sites'=>$sites],'labels'=>$labels];
}

/** No aggregate: only the retained, bounded association set is revalidated. */
function vp3_music_performance_source_check_v1(PDO $pdo,array $scope,int $workspaceId,mixed $binding): void
{
    if(!is_array($binding)||array_diff(array_keys($binding),['version','workspace_owner_user_id','recordings','albums','sites'])
        ||($binding['version']??null)!==1||!is_int($binding['workspace_owner_user_id']??null)
        ||!is_array($binding['recordings']??null)||count($binding['recordings'])>21||!is_array($binding['albums']??null)||!array_is_list($binding['albums'])||count($binding['albums'])>21
        ||!is_array($binding['sites']??null)||count($binding['sites'])>100)
        throw new RuntimeException('This saved report needs an explicit Refresh to capture current source authority.',409);
    $workspace=vp3_music_performance_workspace_v1($pdo,$scope,$workspaceId);
    if((int)$workspace['artist_user_id']!==$binding['workspace_owner_user_id'])throw new RuntimeException('The workspace owner changed. Request a fresh report.',403);
    foreach($binding['recordings'] as $rid=>$record){
        if(!is_string($rid)||music_analytics_v1_uuid($rid)!==$rid||!is_array($record)||array_keys($record)!==['album_id','catalog_track_id','source_track_id']
            ||!is_int($record['album_id'])||$record['album_id']<0
            ||!is_int($record['catalog_track_id'])||$record['catalog_track_id']<1||!is_int($record['source_track_id'])||$record['source_track_id']<0)
            throw new RuntimeException('Saved report recording provenance is unavailable.',409);
        $q=$pdo->prepare('SELECT m.catalog_track_id,m.source_track_id,c.source_track_id AS catalog_source,c.album_id FROM music_recordings_v1 m JOIN artist_catalog_tracks_v181 c ON c.id=m.catalog_track_id AND c.workspace_id=m.workspace_id WHERE m.workspace_id=? AND m.recording_id=?');$q->execute([$workspaceId,$rid]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||(int)$row['catalog_track_id']!==$record['catalog_track_id']||(int)$row['source_track_id']!==$record['source_track_id']||(int)$row['catalog_source']!==$record['source_track_id']||(int)$row['album_id']!==$record['album_id'])
            throw new RuntimeException('A report recording is no longer associated with its original workspace source.',404);
        if($record['source_track_id']>0){$q=$pdo->prepare('SELECT id FROM tracks WHERE id=? AND workspace_id=?');$q->execute([$record['source_track_id'],$workspaceId]);if(!$q->fetchColumn())throw new RuntimeException('A report Player source is no longer in its original workspace.',404);}
    }
    foreach($binding['albums'] as $id){
        if(!is_int($id)||$id<1)throw new RuntimeException('Saved report album provenance is unavailable.',409);
        $q=$pdo->prepare('SELECT id FROM artist_catalog_albums_v181 WHERE workspace_id=? AND id=?');$q->execute([$workspaceId,$id]);if(!$q->fetchColumn())throw new RuntimeException('A report album is unavailable in its original workspace.',404);
    }
    foreach($binding['sites'] as $id=>$origin){
        if(!is_string($id)||music_analytics_v1_uuid($id)!==$id||!is_string($origin)||!preg_match('/\A[a-f0-9]{64}\z/D',$origin))throw new RuntimeException('Saved report site provenance is unavailable.',409);
        $q=$pdo->prepare('SELECT origin FROM music_provider_sites_v1 WHERE workspace_id=? AND site_id=?');$q->execute([$workspaceId,$id]);$current=$q->fetchColumn();
        if(!is_string($current)||!hash_equals($origin,hash('sha256',$current)))throw new RuntimeException('A report site is unavailable in its original workspace.',404);
    }
    // A later dependency read must not retain an earlier account/policy grant.
    $scope=vp3_music_performance_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id'],$pdo->inTransaction());
    $workspace=vp3_music_performance_workspace_v1($pdo,$scope,$workspaceId);
    if((int)$workspace['artist_user_id']!==$binding['workspace_owner_user_id'])throw new RuntimeException('The workspace owner changed. Request a fresh report.',403);
}

function vp3_music_performance_reference_v1(array $reference): array
{
    vp3_music_performance_fields_v1($reference,['kind','id']);
    if(($reference['kind']??null)!=='snapshot'||!is_string($reference['id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$reference['id']))
        throw new RuntimeException('Choose an exact saved music report.',422);
    return ['kind'=>'snapshot','id'=>$reference['id']];
}

function vp3_music_performance_request_key_v1(string $id): string
{
    if(!preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/iD',$id))throw new RuntimeException('Use a stable report request identifier.',422);
    return hash('sha256',strtolower($id));
}

function vp3_music_performance_identity_v1(array $scope,array $request,array $context): array
{
    $kind=$context['kind']??'api';$requested=$context['requested_conversation_id']??$scope['conversation_id'];
    if(!in_array($kind,['api','chat'],true)||!is_int($requested)||$requested<0||$requested>9007199254740991
        ||($kind==='api'&&$requested!==$scope['conversation_id']))throw new RuntimeException('Report request scope changed.',409);
    $key=vp3_music_performance_request_key_v1((string)($context['request_id']??''));
    $identity=['kind'=>$kind,'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$scope['agent_id'],'requested_conversation_id'=>$requested];
    if($kind==='chat'){
        $hash=$context['query_hash']??null;
        if(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash)||!is_int($context['chat_user_message_id']??null)||$context['chat_user_message_id']<1)
            throw new RuntimeException('Report needs its saved user request.',409);
        $identity['query_hash']=$hash;
    }else $identity['request']=$request;
    return ['key'=>$key,'hash'=>vp3_music_performance_hash_v1($identity),'identity'=>$identity];
}

function vp3_music_performance_user_turn_v1(PDO $pdo,array $scope,int $messageId,string $queryHash): void
{
    $q=$pdo->prepare("SELECT message FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
    $q->execute([$messageId,$scope['conversation_id'],$scope['owner_user_id']]);$message=$q->fetchColumn();
    if(!is_string($message)||!hash_equals($queryHash,hash('sha256',trim($message))))throw new RuntimeException('The original performance request is unavailable.',409);
}

function vp3_music_performance_request_row_v1(PDO $pdo,int $owner,string $key,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM music_performance_snapshots_v1 WHERE owner_user_id=? AND request_key=?'.($lock?vp3_music_performance_lock_v1($pdo):''));
    $q->execute([$owner,$key]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_music_performance_row_v1(PDO $pdo,array $scope,array $reference,bool $lock=false): array
{
    if(!vp3_music_performance_ready_v1($pdo))throw new MusicPerformanceUpgradeRequiredV1();
    $ref=vp3_music_performance_reference_v1($reference);
    $q=$pdo->prepare('SELECT * FROM music_performance_snapshots_v1 WHERE id=? AND owner_user_id=? AND agent_id=?'.($lock?vp3_music_performance_lock_v1($pdo):''));
    $q->execute([$ref['id'],$scope['owner_user_id'],$scope['agent_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('This saved music report is unavailable.',404);return $row;
}

function vp3_music_performance_load_v1(PDO $pdo,array $scope,array $row,string $hash,bool $requireBound=true): array
{
    $scope=vp3_music_performance_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id'],$pdo->inTransaction());
    $original=vp3_music_performance_scope_v1($pdo,$scope['user'],$scope['agent_id'],(int)$row['conversation_id'],$pdo->inTransaction());
    if((int)$row['owner_user_id']!==$scope['owner_user_id']||(int)$row['agent_id']!==$scope['agent_id']
        )throw new RuntimeException('Workspace report access changed.',403);
    vp3_music_performance_workspace_v1($pdo,$scope,(int)$row['workspace_id']);
    $identity=vp3_music_performance_json_v1($row['request_json']);$core=vp3_music_performance_json_v1($row['result_json']);
    if(!hash_equals((string)$row['request_hash'],vp3_music_performance_hash_v1($identity))
        ||!hash_equals((string)$row['result_hash'],$hash)||!hash_equals($hash,vp3_music_performance_hash_v1($core))
        ||($core['reference']['id']??null)!==$row['id']||($core['workspace']['id']??null)!==(int)$row['workspace_id']
        ||($core['owner_user_id']??null)!==$scope['owner_user_id']||($core['agent_id']??null)!==$scope['agent_id']
        ||($identity['owner_user_id']??null)!==$scope['owner_user_id']||($identity['agent_id']??null)!==$scope['agent_id']
        ||($identity['kind']??null)!==$row['origin_kind']||($identity['requested_conversation_id']??null)!==(int)$row['requested_conversation_id'])
        throw new RuntimeException('The saved report evidence changed.',409);
    if($row['origin_kind']==='chat'){
        if(($identity['query_hash']??null)!==$row['query_hash'])throw new RuntimeException('The saved report request changed.',409);
        vp3_music_performance_user_turn_v1($pdo,$original,(int)$row['user_message_id'],$row['query_hash']);
        if($row['assistant_message_id']!==null){
            $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND (user_id IS NULL OR user_id=?) AND role='assistant'");
            $q->execute([(int)$row['assistant_message_id'],(int)$row['conversation_id'],$scope['owner_user_id']]);$raw=$q->fetchColumn();
            $context=is_string($raw)?vp3_music_performance_json_v1($raw):[];$marker=$context['music_performance_v1']??[];
            $expected=['protocol'=>VP3_MUSIC_PERFORMANCE_PROTOCOL_V1,'reference'=>['kind'=>'snapshot','id'=>$row['id']],'result_hash'=>$hash,
                'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$scope['agent_id'],'conversation_id'=>(int)$row['conversation_id']];
            if(!is_array($marker)||vp3_music_performance_encode_v1($marker)!==vp3_music_performance_encode_v1($expected)
                ||($context['chat_user_message_id']??null)!==(int)$row['user_message_id'])
                throw new RuntimeException('The original report reply is unavailable.',409);
        }elseif($requireBound)throw new RuntimeException('The report reply is still being recovered. Retry the original request.',409);
    }
    vp3_music_performance_source_check_v1($pdo,$original,(int)$row['workspace_id'],$core['private_source_v1']??null);
    // Complete source/message projection before the final current scope check.
    $scope=vp3_music_performance_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id'],$pdo->inTransaction());
    vp3_music_performance_scope_v1($pdo,$scope['user'],$scope['agent_id'],(int)$row['conversation_id'],$pdo->inTransaction());
    vp3_music_performance_source_check_v1($pdo,$scope,(int)$row['workspace_id'],$core['private_source_v1']);
    vp3_music_performance_scope_v1($pdo,$scope['user'],$scope['agent_id'],(int)$row['conversation_id'],$pdo->inTransaction());
    unset($core['private_source_v1']);
    $core['reference']=['kind'=>'snapshot','id'=>$row['id']];
    $core['conversation_id']=$scope['conversation_id'];$core['origin']=['conversation_id'=>(int)$row['conversation_id'],'message_id'=>$row['assistant_message_id']===null?null:(int)$row['assistant_message_id']];
    $core['result_hash']=$hash;return $core;
}

function vp3_music_performance_read_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $reference,string $resultHash): array
{
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
    return vp3_music_performance_load_v1($pdo,$scope,vp3_music_performance_row_v1($pdo,$scope,$reference),$resultHash);
}

function vp3_music_performance_normalize_v1(array $request,int $now): array
{
    vp3_music_performance_fields_v1($request,['view','selectors']);$view=$request['view']??'';$selectors=$request['selectors']??null;
    if(!is_array($selectors)||array_is_list($selectors))throw new RuntimeException('Choose music report selectors.',422);
    if($view==='dated'){
        vp3_music_performance_fields_v1($selectors,['workspace_id','period','start_date','end_date','timezone','channel','traffic','recording_id','album_id','site_id']);
        $input=['protocol'=>MUSIC_ANALYTICS_V1_PROTOCOL,'action'=>'report']+$selectors+['limit'=>20,'offset'=>0];$filters=music_analytics_v1_filters($input,$now);
        $normalized=array_intersect_key($filters,array_flip(['workspace_id','period','start_date','end_date','timezone','channel','traffic','recording_id','album_id','site_id']));$normalized['period']='custom';
    }elseif($view==='totals'){
        vp3_music_performance_fields_v1($selectors,['workspace_id','channel','traffic']);
        $input=['protocol'=>MUSIC_LISTENING_TOTALS_V1_PROTOCOL,'action'=>'report','scope'=>'workspace','group'=>'tracks']+$selectors+['limit'=>20,'offset'=>0];
        $filters=music_listening_totals_v1_filters($input);$normalized=array_intersect_key($filters,array_flip(['workspace_id','channel','traffic']));
    }else throw new RuntimeException('Choose a dated report or all-retained totals.',422);
    return ['view'=>$view,'selectors'=>$normalized,'filters'=>$filters];
}

/** Prior period uses equal inclusive calendar labels, not fixed-duration seconds. */
function vp3_music_performance_previous_v1(array $filters,int $now): array
{
    $utc=new DateTimeZone('UTC');$start=new DateTimeImmutable($filters['start_date'],$utc);$end=new DateTimeImmutable($filters['end_date'],$utc);
    $days=(int)$start->diff($end)->days+1;$input=array_intersect_key($filters,array_flip(['workspace_id','timezone','channel','traffic','recording_id','album_id','site_id']));
    $input+=['protocol'=>MUSIC_ANALYTICS_V1_PROTOCOL,'action'=>'report','period'=>'custom','start_date'=>$start->modify('-'.$days.' days')->format('Y-m-d'),
        'end_date'=>$start->modify('-1 day')->format('Y-m-d'),'limit'=>20,'offset'=>0];
    return music_analytics_v1_filters($input,$now);
}

/** Both periods share the canonical reader and one consistent database snapshot. */
function vp3_music_performance_aggregate_v1(PDO $pdo,array $user,array $normalized,int $now): array
{
    if($pdo->inTransaction())throw new RuntimeException('Open performance outside an existing transaction.',409);
    $filters=$normalized['filters'];$wid=$filters['workspace_id'];
    if(!music_analytics_v1_can_view($pdo,$user,$wid))throw new RuntimeException('Current workspace management permission is required.',403);
    $previous=$normalized['view']==='dated'?vp3_music_performance_previous_v1($filters,$now):null;
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');}else $pdo->beginTransaction();
    try{
        if(!music_analytics_v1_can_view($pdo,$user,$wid))throw new RuntimeException('Workspace access changed.',403);
        $current=$normalized['view']==='dated'?music_analytics_v1_snapshot($pdo,$filters,$now):music_listening_totals_v1_snapshot($pdo,$filters,$now);
        $prior=$previous===null?null:music_analytics_v1_snapshot($pdo,$previous,$now);
        $sources=vp3_music_performance_source_capture_v1($pdo,$normalized,$current);$pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    if(!music_analytics_v1_can_view($pdo,$user,$wid))throw new RuntimeException('Workspace access changed.',403);
    return [$current,$prior,$sources];
}

function vp3_music_performance_comparison_v1(array $current,array $previous,int $now): array
{
    $deltas=[];foreach(['qualified_plays','listening_ms'] as $metric){$a=$current['summary'][$metric];$b=$previous['summary'][$metric];
        $deltas[$metric]=['current'=>$a,'previous'=>$b,'absolute'=>$a-$b,'relative_percent'=>$b>0?round(100*($a-$b)/$b,2):null];}
    $a=$current['summary']['completion_percent'];$b=$previous['summary']['completion_percent'];
    $deltas['completion_percent']=['current'=>$a,'previous'=>$b,'percentage_points'=>$a===null||$b===null?null:round($a-$b,2)];
    $notes=[];$zone=new DateTimeZone($current['period']['timezone']);$today=(new DateTimeImmutable('@'.intdiv($now,1000)))->setTimezone($zone)->format('Y-m-d');
    if(!vp3_music_performance_measured_v1($current['availability'],$current['filters']))$notes[]='This selection has no available measured-listening source, so qualified-listen and completion comparisons are unavailable. Legacy counts remain separate historical evidence.';
    if($current['period']['end_date']===$today)$notes[]='The current period includes today, which is not complete; these are equal calendar periods, not equal elapsed-time windows.';
    foreach(['current'=>$current,'previous'=>$previous] as $label=>$report){
        if(vp3_music_performance_missing_sources_v1($report['availability'],$report['filters']))$notes[]=ucfirst($label).' period covers only available selected measurement sources.';
        if(($report['coverage']['ongoing_sessions']??0)>0)$notes[]=ucfirst($label).' period includes ongoing sessions whose accepted totals can change.';
        if(($report['coverage']['unknown_duration_sessions']??0)>0)$notes[]=ucfirst($label).' period includes unknown durations; completion uses known-duration starts only.';
        if(($report['coverage']['partial_sessions']??0)>0)$notes[]=ucfirst($label).' period includes partial sessions.';
    }
    return ['basis'=>'preceding_equal_calendar_days_v1','status'=>$notes?'limited':'available','period'=>$previous['period'],
        'summary'=>$previous['summary'],'coverage'=>$previous['coverage'],'availability'=>$previous['availability'],'deltas'=>$deltas,'notes'=>$notes];
}

function vp3_music_performance_metrics_v1(array $row): array
{return array_intersect_key($row,array_flip(array_keys(music_analytics_v1_metrics())));}

function vp3_music_performance_core_v1(PDO $pdo,array $scope,array $normalized,array $current,?array $previous,int $now,string $id): array
{
    $view=$normalized['view'];$selectors=$normalized['selectors'];$wid=$selectors['workspace_id'];
    $workspace=music_workspace_resources_v330_workspace($pdo,$wid);
    $rows=$view==='dated'?$current['tracks']:$current['groups']['rows'];$ranking=[];
    foreach($rows as $row)$ranking[]=['recording_id'=>$row['recording_id'],'catalog_track_id'=>$row['catalog_track_id'],'title'=>$row['title'],
        'album_id'=>$row['album_id']??null,'album_title'=>$row['album_title']??null,'metrics'=>$view==='dated'?vp3_music_performance_metrics_v1($row):$row['metrics']];
    $pagination=$view==='dated'?$current['pagination']['tracks']:array_intersect_key($current['groups'],array_flip(['total','offset','limit','has_more']));
    $sources=null;
    if($view==='dated'){
        $sources=['sites'=>$current['sites']];
        foreach(['pages'=>['url','site_id','provenance'],'surfaces'=>['surface']] as $group=>$fields)$sources[$group]=[
            'items'=>array_map(static fn(array $row):array=>array_intersect_key($row,array_flip($fields))+['metrics'=>vp3_music_performance_metrics_v1($row)],$current[$group]),
            'pagination'=>$current['pagination'][$group]];
    }
    $core=['protocol'=>VP3_MUSIC_PERFORMANCE_PROTOCOL_V1,'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$scope['agent_id'],
        'conversation_id'=>$scope['conversation_id'],'origin'=>['conversation_id'=>$scope['conversation_id'],'message_id'=>null],
        'reference'=>['kind'=>'snapshot','id'=>$id],'workspace'=>['id'=>$wid,'name'=>music_analytics_v1_text($workspace['workspace_name'])],
        'view'=>$view,'snapshot_at'=>gmdate('c',intdiv($now,1000)),'period'=>$current['period']??null,'selectors'=>$selectors,'summary'=>$current['summary'],
        'ranking'=>['metric'=>$view==='dated'?'listening_ms':'qualified_plays','items'=>$ranking,'pagination'=>$pagination],
        'coverage'=>$current['coverage'],'availability'=>$current['availability'],'history'=>$current['history']??null,
        'comparison'=>$previous===null?null:vp3_music_performance_comparison_v1($current,$previous,$now),'source_activity'=>$sources,
        'actions'=>[['type'=>'open_report','label'=>'Open report','url'=>vp3_music_performance_destination_href_v1($view,$selectors)],
            ['type'=>'refresh','label'=>'Refresh','view'=>$view,'selectors'=>$selectors]]];
    [$core['observations'],$core['recommendation']]=vp3_music_performance_explain_v1($core);return $core;
}

/** Schema availability is distinct from the sources selected by this report. */
function vp3_music_performance_measured_v1(array $availability,array $selectors): bool
{
    $channel=$selectors['channel']??'all';
    if(($selectors['site_id']??'')!=='')return in_array($channel,['all','provider'],true)&&($availability['provider']??'')==='available';
    return (in_array($channel,['all','native'],true)&&($availability['native']??'')==='available')
        ||(in_array($channel,['all','provider'],true)&&($availability['provider']??'')==='available');
}

function vp3_music_performance_missing_sources_v1(array $availability,array $selectors): array
{
    $channel=$selectors['channel']??'all';
    $selected=($selectors['site_id']??'')!==''?['provider']:($channel==='all'?['native','provider']:[$channel]);
    if($channel==='all'&&($selectors['traffic']??'audience')==='all'&&($selectors['site_id']??'')==='')$selected[]='legacy';
    if(in_array('provider',$selected,true)&&array_key_exists('delivery',$availability))$selected[]='delivery';
    return array_values(array_filter($selected,static fn(string $source):bool=>($availability[$source]??'unavailable')==='unavailable'));
}

function vp3_music_performance_explain_v1(array $core): array
{
    $s=$core['summary'];$observations=[];$comparison=$core['comparison'];$measured=vp3_music_performance_measured_v1($core['availability'],$core['selectors']);
    if($comparison!==null&&$measured){
        $delta=$comparison['deltas']['qualified_plays'];$direction=$delta['absolute']>0?'up':($delta['absolute']<0?'down':'unchanged');
        $text=$s['qualified_plays'].' qualified listens, '.$direction.($delta['absolute']!==0?' '.abs($delta['absolute']):'').' from '.$delta['previous'].' in '.$comparison['period']['start_date'].' through '.$comparison['period']['end_date'].'.';
        if($delta['relative_percent']!==null&&$delta['absolute']!==0)$text.=' The change is '.abs($delta['relative_percent']).'%.';
        elseif($delta['previous']===0)$text.=' The prior value is zero, so a percentage change is not defined.';
        $observations[]=['kind'=>'qualified_change','text'=>$text];
        $completion=$comparison['deltas']['completion_percent'];
        $observations[]=['kind'=>'completion_change','text'=>$completion['percentage_points']===null
            ?'Completion comparison is unavailable because at least one period has no known-duration starts.'
            :'Completion is '.$s['completion_percent'].'% ('.$s['completed_plays'].' of '.$s['completion_known_plays'].' known-duration starts), a change of '.$completion['percentage_points'].' percentage points.'];
    }elseif($measured)$observations[]=['kind'=>'qualified_change','text'=>$s['qualified_plays'].' qualified listens across retained measured history; this is not proof of complete lifetime history.'];
    else $observations[]=['kind'=>'coverage','text'=>'This selection has no available measured-listening source; legacy session counts are separate historical evidence.'];
    if($measured&&$core['ranking']['items']){$lead=$core['ranking']['items'][0];if($lead['metrics'][$core['ranking']['metric']]>0)$observations[]=['kind'=>'leading_track','text'=>'“'.$lead['title'].'” leads the reported songs by '.($core['ranking']['metric']==='listening_ms'?'accepted listening time':'qualified listens').'.'];}
    $pages=$core['source_activity']['pages']['items']??[];
    if($measured)foreach($pages as $page)if(is_string($page['url']??null)&&$page['url']!==''&&$page['metrics']['listening_ms']>0){
        $source=match($page['provenance']){
            'same_origin_referrer_match'=>'The page matches the VP3 player’s referrer.',
            'same_origin_referrer'=>'The page comes from the VP3 player’s referrer.',
            'client_claimed_same_origin'=>'The player reported this page; its referrer was not matched.',
            'registered_site_reported_page'=>'A registered artist site reported this page.',
            default=>'Its source context is unavailable.',
        };
        $observations[]=['kind'=>'leading_page','text'=>'The leading identified playback page shown is '.$page['url'].', with '.$page['metrics']['qualified_plays'].' qualified listens. '.$source];break;
    }
    if($comparison!==null&&$comparison['notes'])$observations[]=['kind'=>'coverage','text'=>implode(' ',array_slice($comparison['notes'],0,3))];
    $observations[]=['kind'=>'coverage','text'=>'Qualified listens count sessions with at least 10 seconds accepted. They do not identify unique people or explain what caused a change.'];
    $action=$core['actions'][0];$kind='review_song';$text='Review the leading song and its audience observations.';
    if(!$measured||vp3_music_performance_missing_sources_v1($core['availability'],$core['selectors'])){$kind='review_coverage';$text='Review measurement coverage before drawing a conclusion about these totals.';$action['label']='Review report coverage';}
    elseif($s['starts']===0){$kind='collect_evidence';$text='Open the report to check source availability and collect more measured playback before comparing performance.';$action['label']='Review listening evidence';}
    elseif(($core['coverage']['unknown_duration_sessions']??0)>0||$s['completion_percent']===null){$kind='review_completion';$text='Review the report’s duration coverage before interpreting completion.';$action['label']='Review completion coverage';}
    elseif($pages){$kind='review_source';$text='Review the playback-page breakdown to see where the measured activity was reported.';$action['label']='Review playback pages';$action['url']=vp3_music_performance_destination_href_v1($core['view'],$core['selectors'],'pages');}
    elseif($core['ranking']['items']&&$core['view']==='dated'){$selectors=$core['selectors'];$selectors['recording_id']=$core['ranking']['items'][0]['recording_id'];$action['label']='Review leading song';$action['url']=vp3_music_performance_destination_href_v1('dated',$selectors);}
    else{$kind='review_coverage';$text='Review the report and its retained-history coverage.';$action['label']='Review report';}
    return [array_slice($observations,0,7),['kind'=>$kind,'text'=>$text,'action'=>$action]];
}

function vp3_music_performance_proof_v1(array $row): ?array
{
    if((int)$row['review_expires_at']<time())return null;
    $generation=(string)$row['sequence_id'];
    return ['reference'=>['kind'=>'snapshot','id'=>$row['id']],'result_hash'=>$row['result_hash'],
        'token'=>hash('sha256',vp3_music_performance_encode_v1([$row['review_nonce'],$row['id'],$row['result_hash'],$generation])),
        'expires_at'=>gmdate('c',(int)$row['review_expires_at']),'generation'=>$generation];
}

function vp3_music_performance_report_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $request,array $context=[]): array
{
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
    if(!vp3_music_performance_ready_v1($pdo))throw new MusicPerformanceUpgradeRequiredV1();
    if($pdo->inTransaction())throw new RuntimeException('Open performance outside an existing transaction.',409);
    $identity=vp3_music_performance_identity_v1($scope,$request,$context);
    $prior=vp3_music_performance_request_row_v1($pdo,$scope['owner_user_id'],$identity['key']);
    if($prior!==null){
        if(!hash_equals($prior['request_hash'],$identity['hash']))throw new RuntimeException('This request identifier belongs to a different report.',409);
        $performance=vp3_music_performance_load_v1($pdo,$scope,$prior,$prior['result_hash'],false);
        $response=['ok'=>true,'performance'=>$performance,'replayed'=>true];if(($proof=vp3_music_performance_proof_v1($prior))!==null)$response['music_performance_review_v1']=$proof;return $response;
    }
    $now=$context['now_ms']??(int)floor(microtime(true)*1000);if(!is_int($now)||$now<1||$now>9007199254740991)throw new RuntimeException('Invalid report clock.',422);
    $normalized=vp3_music_performance_normalize_v1($request,$now);
    vp3_music_performance_workspace_v1($pdo,$scope,$normalized['selectors']['workspace_id']);
    if(($context['kind']??'api')==='chat')vp3_music_performance_user_turn_v1($pdo,$scope,$context['chat_user_message_id'],$context['query_hash']);
    [$current,$previous,$sources]=vp3_music_performance_aggregate_v1($pdo,$scope['user'],$normalized,$now);
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
    $id=bin2hex(random_bytes(16));$core=vp3_music_performance_core_v1($pdo,$scope,$normalized,$current,$previous,$now,$id);
    $core['private_source_v1']=$sources['binding'];$core['selection_labels']=$sources['labels'];
    vp3_music_performance_source_check_v1($pdo,$scope,$normalized['selectors']['workspace_id'],$sources['binding']);
    $body=vp3_music_performance_encode_v1($core);if(strlen($body)>262144)throw new RuntimeException('This performance report exceeds its saved evidence bound.',422);
    vp3_music_performance_begin_v1($pdo);
    try{
        $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId,true);
        vp3_music_performance_workspace_v1($pdo,$scope,$normalized['selectors']['workspace_id']);
        $prior=vp3_music_performance_request_row_v1($pdo,$scope['owner_user_id'],$identity['key'],true);$replayed=$prior!==null;
        if($prior!==null){if(!hash_equals($prior['request_hash'],$identity['hash']))throw new RuntimeException('This request identifier belongs to a different report.',409);$row=$prior;}
        else{
            if(($context['kind']??'api')==='chat')vp3_music_performance_user_turn_v1($pdo,$scope,$context['chat_user_message_id'],$context['query_hash']);
            $q=$pdo->prepare('INSERT INTO music_performance_snapshots_v1 (id,owner_user_id,agent_id,conversation_id,request_key,request_hash,request_json,origin_kind,requested_conversation_id,query_hash,user_message_id,workspace_id,result_json,result_hash,created_ms,review_nonce,review_expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$id,$scope['owner_user_id'],$agentId,$conversationId,$identity['key'],$identity['hash'],vp3_music_performance_encode_v1($identity['identity']),$context['kind']??'api',
                $identity['identity']['requested_conversation_id'],$context['query_hash']??'',($context['kind']??'api')==='chat'?$context['chat_user_message_id']:0,
                $normalized['selectors']['workspace_id'],$body,vp3_music_performance_hash_v1($core),$now,bin2hex(random_bytes(32)),time()+900]);
            $row=vp3_music_performance_request_row_v1($pdo,$scope['owner_user_id'],$identity['key'],true);
        }
        $performance=vp3_music_performance_load_v1($pdo,$scope,$row,$row['result_hash'],false);$pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);$performance=vp3_music_performance_load_v1($pdo,$scope,$row,$row['result_hash'],false);
    $response=['ok'=>true,'performance'=>$performance,'replayed'=>$replayed];if(($proof=vp3_music_performance_proof_v1($row))!==null)$response['music_performance_review_v1']=$proof;return $response;
}

function vp3_music_performance_replay_proof_v1(PDO $pdo,array $user,int $agentId,int $currentConversationId,array $reference,string $resultHash,string $originalRequestKey,int $originalRequestedConversationId,int $originalUserMessageId): ?array
{
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$currentConversationId);$row=vp3_music_performance_row_v1($pdo,$scope,$reference);
    vp3_music_performance_load_v1($pdo,$scope,$row,$resultHash,false);
    if($row['origin_kind']!=='chat'||(int)$row['conversation_id']!==$currentConversationId||!hash_equals($row['request_key'],$originalRequestKey)||(int)$row['requested_conversation_id']!==$originalRequestedConversationId||(int)$row['user_message_id']!==$originalUserMessageId)
        throw new RuntimeException('The original report request does not match.',409);
    return vp3_music_performance_proof_v1($row);
}

function vp3_music_performance_review_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $reference,string $resultHash,string $token,string $generation): array
{
    if($pdo->inTransaction())throw new RuntimeException('Review the report outside an existing transaction.',409);
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);vp3_music_performance_begin_v1($pdo);
    try{
        $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId,true);$row=vp3_music_performance_row_v1($pdo,$scope,$reference,true);
        vp3_music_performance_load_v1($pdo,$scope,$row,$resultHash);
        if((int)$row['conversation_id']!==$conversationId)throw new RuntimeException('Acknowledge the live report only in its original private Chat.',409);
        $expected=hash('sha256',vp3_music_performance_encode_v1([$row['review_nonce'],$row['id'],$row['result_hash'],(string)$row['sequence_id']]));
        if($generation!==(string)$row['sequence_id']||!hash_equals($expected,$token))throw new RuntimeException('The displayed report acknowledgment is invalid.',409);
        $replayed=$row['reviewed_at']!==null;
        if(!$replayed){if((int)$row['review_expires_at']<time())throw new RuntimeException('This report acknowledgment expired. Open a fresh report to review it.',410);$row['reviewed_at']=time();
            $pdo->prepare('UPDATE music_performance_snapshots_v1 SET reviewed_at=? WHERE id=? AND reviewed_at IS NULL')->execute([$row['reviewed_at'],$row['id']]);}
        vp3_music_performance_load_v1($pdo,$scope,$row,$resultHash);$pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    return ['ok'=>true,'reference'=>$reference,'result_hash'=>$resultHash,'reviewed_at'=>gmdate('c',(int)$row['reviewed_at']),'replayed'=>$replayed,'generation'=>$generation];
}

/** Existing-only last acknowledged report; no aggregate, inference, proof or write. */
function vp3_music_performance_latest_reviewed_v1(PDO $pdo,array $user,int $agentId,int $conversationId): ?array
{
    if(!vp3_music_performance_ready_v1($pdo))return null;
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);
    $q=$pdo->prepare('SELECT * FROM music_performance_snapshots_v1 WHERE owner_user_id=? AND agent_id=? AND reviewed_at IS NOT NULL ORDER BY sequence_id DESC LIMIT 1');
    $q->execute([$scope['owner_user_id'],$agentId]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)return null;
    try{$result=vp3_music_performance_load_v1($pdo,$scope,$row,$row['result_hash']);}
    catch(RuntimeException $error){if(in_array((int)$error->getCode(),[403,404,409,410,503],true))return null;throw $error;}
    return array_intersect_key($result,array_flip(['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash','workspace','view','snapshot_at','period','selectors','selection_labels','summary','coverage','availability','actions','observations','recommendation','origin']));
}

/** Final optional-source guard: no new lookup, aggregate, proof or review. */
function vp3_music_performance_latest_guard_v1(PDO $pdo,array $user,int $agentId,int $cid,?array $projection): ?array
{
    if($projection===null)return null;
    try{
        if(($projection['protocol']??null)!==VP3_MUSIC_PERFORMANCE_PROTOCOL_V1||($projection['owner_user_id']??null)!==(int)$user['id']
            ||($projection['agent_id']??null)!==$agentId||($projection['conversation_id']??null)!==$cid||!is_array($projection['reference']??null)||!is_string($projection['result_hash']??null))return null;
        $current=vp3_music_performance_read_v1($pdo,$user,$agentId,$cid,$projection['reference'],$projection['result_hash']);
        return array_intersect_key($current,array_flip(['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash','workspace','view','snapshot_at','period','selectors','selection_labels','summary','coverage','availability','actions','observations','recommendation','origin']));
    }catch(Throwable){return null;}
}
