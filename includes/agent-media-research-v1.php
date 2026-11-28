<?php
declare(strict_types=1);

require_once __DIR__.'/agent-artist-research-v1.php';
require_once __DIR__.'/agent-initiative-runtime-v1.php';
require_once __DIR__.'/agent-initiative-research-status-v1.php';

const VP3_MEDIA_RESEARCH_PROTOCOL_V1='vp3_media_research_v1';

/** Explicit installer only. Bookmarks contain identities and access provenance,
 * never a second copy of a research result or a new research grant. */
function vp3_media_research_schema_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install the research library outside a transaction.');
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';$text=$sqlite?'TEXT':'LONGTEXT';
    $tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS media_research_saved_v1 (
        id CHAR(32) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_id BIGINT UNSIGNED NOT NULL,
        reference_key CHAR(64) NOT NULL,source_kind VARCHAR(12) NOT NULL,source_id BIGINT UNSIGNED NOT NULL,
        result_hash CHAR(64) NOT NULL,origin_conversation_id BIGINT UNSIGNED NOT NULL,
        provenance_json {$text} NOT NULL,revision BIGINT NOT NULL,saved TINYINT NOT NULL,
        created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL,
        UNIQUE(owner_user_id,agent_id,reference_key),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ){$tail}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS media_research_requests_v1 (
        owner_user_id INT UNSIGNED NOT NULL,request_key CHAR(64) NOT NULL,
        agent_id BIGINT UNSIGNED NOT NULL,conversation_id BIGINT UNSIGNED NOT NULL,
        request_hash CHAR(64) NOT NULL,saved_id CHAR(32) NOT NULL,created_at BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,request_key),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ){$tail}");
}

function vp3_media_research_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT id,owner_user_id,agent_id,reference_key,source_kind,source_id,result_hash,origin_conversation_id,provenance_json,revision,saved,created_at,updated_at FROM media_research_saved_v1 WHERE 1=0');
        $pdo->query('SELECT owner_user_id,request_key,agent_id,conversation_id,request_hash,saved_id,created_at FROM media_research_requests_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}

function vp3_media_research_fields_v1(array $value,array $allowed): void
{
    if(array_diff(array_keys($value),$allowed))throw new RuntimeException('Unexpected research request field.',422);
}

function vp3_media_research_json_v1(string $value): array
{
    if(strlen($value)>262144)throw new RuntimeException('Research evidence exceeds its read bound.',409);
    try{$decoded=json_decode($value,true,64,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('Research evidence is unavailable.',409);}
    if(!is_array($decoded))throw new RuntimeException('Research evidence is unavailable.',409);
    return $decoded;
}

function vp3_media_research_hash_v1(mixed $value): string
{
    return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
}

function vp3_media_research_reference_v1(array $reference): array
{
    $kind=$reference['kind']??null;
    if($kind==='saved'){
        vp3_media_research_fields_v1($reference,['kind','id']);
        if(!is_string($reference['id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$reference['id']))throw new RuntimeException('Choose an exact saved research item.',422);
        return ['kind'=>'saved','id'=>$reference['id']];
    }
    $field=match($kind){'initiative'=>'run_id','chat'=>'message_id','reminder'=>'reminder_id',default=>throw new RuntimeException('Choose an exact research result.',422)};
    vp3_media_research_fields_v1($reference,['kind',$field]);$id=$reference[$field]??null;
    if(!is_int($id)||$id<1||$id>9007199254740991)throw new RuntimeException('Choose an exact research result.',422);
    return ['kind'=>$kind,$field=>$id];
}

/** Resolve both the current destination and every original private Chat.
 * Pausing autonomous Initiative does not delete an explicitly requested read. */
function vp3_media_research_scope_v1(PDO $pdo,array $user,int $agent,int $cid,bool $lock=false): array
{
    if($agent<0||$cid<1||$agent>9007199254740991||$cid>9007199254740991
        ||(int)($user['id']??0)<1||vp3_participant_scope_v1()!==null)throw new RuntimeException('Use your private Agent Chat for research.',403);
    $resolved=vp3_agent_chat_resolve_agent_v380($pdo,$user,$agent);
    $principal=vp3_agent_chat_principal_v380($user,$resolved);
    $live=vp3_capability_live_user_v1($pdo,$user,$principal,['conversation_id'=>$cid],null);
    if(!has_permission('account.access',$live)||!has_permission('chat.access',$live)
        ||!vp3_agent_chat_conversation_v380($pdo,$cid,(int)$live['id'],$resolved,$lock))throw new RuntimeException('Research Chat access changed.',403);
    return ['user'=>$live,'principal'=>$principal,'owner_user_id'=>(int)$live['id'],'agent_id'=>$agent,'conversation_id'=>$cid];
}

function vp3_media_research_origin_v1(PDO $pdo,array $scope,int $cid): void
{
    vp3_media_research_scope_v1($pdo,$scope['user'],$scope['agent_id'],$cid,$pdo->inTransaction());
}

function vp3_media_research_saved_reference_v1(array $row): array
{
    return vp3_media_research_reference_v1(['kind'=>$row['source_kind'],
        $row['source_kind']==='initiative'?'run_id':'message_id'=>(int)$row['source_id']]);
}

function vp3_media_research_saved_row_v1(PDO $pdo,array $scope,array $reference): ?array
{
    if($reference['kind']==='reminder')return null;
    if(!vp3_media_research_ready_v1($pdo))return null;
    $q=$pdo->prepare('SELECT * FROM media_research_saved_v1 WHERE owner_user_id=? AND agent_id=? AND '.($reference['kind']==='saved'?'id=?':'reference_key=?'));
    $q->execute([$scope['owner_user_id'],$scope['agent_id'],$reference['kind']==='saved'?$reference['id']:vp3_media_research_hash_v1($reference)]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    $original=vp3_media_research_saved_reference_v1($row);
    if(!hash_equals((string)$row['reference_key'],vp3_media_research_hash_v1($original))
        ||(int)$row['revision']<1||!in_array((int)$row['saved'],[0,1],true)
        ||!preg_match('/\A[a-f0-9]{64}\z/D',(string)$row['result_hash']))throw new RuntimeException('Saved research identity changed.',409);
    return $row;
}

/** Only the exact completed worker attempt and receipt establish a result. */
function vp3_media_research_initiative_v1(PDO $pdo,array $scope,array $reference): array
{
    $q=$pdo->prepare("SELECT r.id AS run_id,r.goal,r.status AS run_status,a.id AS action_id,a.attempt_count,
        a.result_json,a.completed_at AS action_completed_at FROM agent_workflow_runs r
        JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
            AND a.sequence_no=1 AND a.action_key='initiative.prepare' AND a.capability_key='initiative.prepare'
            AND a.execution_target='cloud' AND a.status='completed'
        WHERE r.id=? AND r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=?
            AND r.workflow_type='initiative' AND r.source_kind='agent_initiative'
            AND r.capability_key='initiative.prepare' AND r.execution_target='cloud' AND r.status='completed'");
    $q->execute([$reference['run_id'],$scope['owner_user_id'],$scope['agent_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('This research result is unavailable.',404);
    $goal=vp3_media_research_json_v1((string)$row['goal']);$binding=$goal['binding']??null;$cid=$binding['conversation_id']??null;
    $kind=match($goal['tool']??null){'artist.research'=>'artist','topic.research'=>'topic',default=>null};
    $source=$goal['primary']??null;
    if(!is_array($binding)||!is_int($cid)||$cid<1||$kind===null
        ||vp3_initiative_binding_agent_v1($binding)!==$scope['agent_id']
        ||($binding['owner_user_id']??($scope['agent_id']===0?$scope['owner_user_id']:null))!==$scope['owner_user_id']
        ||!is_string($source)||!preg_match('/\A(?:native-artist-interest|artist-interest|topic-interest):[a-f0-9]{64}\z/D',$source)
        ||!vp3_public_research_source_ref_valid_v1($kind,$source)
        ||!is_array($goal['sources']??null)||array_keys($goal['sources'])!==[$source]
        ||!is_bool($goal['report']??null))throw new RuntimeException('Research source identity changed.',409);
    vp3_media_research_origin_v1($pdo,$scope,$cid);
    if(!vp3_initiative_research_status_receipt_v1($pdo,$scope['owner_user_id'],$row))throw new RuntimeException('Research completion receipt is unavailable.',409);
    $result=vp3_media_research_json_v1((string)$row['result_json']);$raw=$result['initiative_tool_result']??null;
    $work=is_array($raw)?vp3_initiative_research_tool_result_v1($raw):null;
    if($work===null||($result['effect_state']??null)!=='private_draft_ready'
        ||($result['initiative_draft']??null)!==$work['draft']
        ||$work['output']['type']!=='initiative_'.$kind.'_research'||$work['output']['source_ref']!==$source
        ||$work['output']['source_revision']!==$goal['sources'][$source])throw new RuntimeException('Research evidence changed.',409);
    $checked=strtotime($work['output']['checked_at']);
    if($checked===false||$checked>time())throw new RuntimeException('Research timestamp is unavailable.',409);
    $delivery=$result['initiative_delivery']??null;$message=null;
    if(in_array($delivery,['private','pending'],true)){
        if(!in_array($result['initiative_message_id']??null,[0,'0'],true))throw new RuntimeException('Private research delivery changed.',409);
    }elseif($delivery==='delivered'){
        $completion=vp3_initiative_research_status_completion_v1($pdo,$scope['owner_user_id'],$scope['agent_id'],$cid,$row,$goal,time(),true);
        if($completion===null||!isset($completion['message_id']))throw new RuntimeException('The posted research result changed.',409);
        $message=$completion['message_id'];
    }else throw new RuntimeException('This research result is unavailable.',409);
    $content=['reference'=>$reference,'kind'=>$kind,'body'=>$work['draft'],'checked_at'=>$work['output']['checked_at'],
        'status'=>$work['output']['status'],'delivery'=>$delivery,'origin'=>['conversation_id'=>$cid,'message_id'=>$message],
        'sources'=>$work['sources'],'brief'=>$work['output']['brief_v1']??null,'tool_receipt'=>$work['tool_receipt'],
        'title'=>$work['output']['public_subject']??'','focus'=>$work['output']['research_focus']??($kind==='artist'
            ?(($goal['focus']??null)==='playlist'?'videos':(in_array($goal['focus']??null,['news','shows','merch','videos'],true)?$goal['focus']:'overview')):'topic'),
        '_source_ref'=>$source,'_source_revision'=>$work['output']['source_revision'],
        '_playlist_run_id'=>($work['output']['playlist_run_id']??null)===$reference['run_id']?$reference['run_id']:null];
    // Delivery can legitimately move pending -> delivered without changing the
    // immutable research selected by a bookmark or a reviewed timed revisit.
    $content['result_hash']=vp3_media_research_hash_v1(['research-result-v1',$scope['owner_user_id'],$scope['agent_id'],$reference,$cid,$goal,$work]);
    return $content;
}

/** A direct result belongs to its exact stored owner request, not merely an
 * assistant message with an attractive research-shaped client object. */
function vp3_media_research_chat_v1(PDO $pdo,array $scope,array $reference): array
{
    $q=$pdo->prepare("SELECT m.id,m.conversation_id,m.message,m.context_json,m.created_at
        FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE m.id=? AND m.role='assistant' AND m.user_id IS NULL AND c.user_id=? AND CAST(COALESCE(c.user_agent_id,0) AS CHAR)=?");
    $q->execute([$reference['message_id'],$scope['owner_user_id'],$scope['agent_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('This research result is unavailable.',404);
    $cid=(int)$row['conversation_id'];vp3_media_research_origin_v1($pdo,$scope,$cid);
    $context=vp3_media_research_json_v1((string)$row['context_json']);$receipt=vp3_tool_receipt_normalize_v1($context['tool_receipt']??null);
    $kind=match($receipt['capability']??null){'artist.research'=>'artist','topic.research'=>'topic',default=>null};
    $plan=$kind===null?null:($context[$kind.'_research_v1']??null);$userMessage=$context['chat_user_message_id']??null;
    if($kind===null||!is_array($plan)||($plan['mode']??null)!=='direct'
        ||!is_int($userMessage)||$userMessage<1||$userMessage>=$reference['message_id']
        ||($context['agent']['id']??null)!==$scope['agent_id']
        ||($context['agent']['kind']??null)!==($scope['agent_id']===0?'system':'user_agent')
        ||($receipt['operation']??null)!=='search'||($receipt['record_id']??null)!==0
        ||!in_array($receipt['status']??null,['read_complete','no_matches'],true)
        ||($plan['status']??null)!==$receipt['status'])throw new RuntimeException('Direct research evidence is unavailable.',409);
    $q=$pdo->prepare("SELECT message FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
    $q->execute([$userMessage,$cid,$scope['owner_user_id']]);$request=$q->fetchColumn();
    $approved=is_string($request)?vp3_public_research_plan_v1($request):null;
    $publicPlan=array_intersect_key($plan,array_flip($kind==='artist'?['mode','artist','location','focus']:['mode','topic']));
    if(!is_array($approved)||$approved!==$publicPlan||!vp3_public_research_plan_valid_v1($publicPlan))throw new RuntimeException('The original research request is unavailable.',409);
    $sources=[];
    foreach($context['sources']??[] as $source){
        if(!is_array($source))throw new RuntimeException('Research sources changed.',409);
        if(preg_match('/\A(?:artist|topic)-web:/D',(string)($source['source']??'')))$sources[]=$source;
    }
    $checked=$plan['checked_at']??null;$data=['status'=>$receipt['status'],'reason'=>'','answer'=>$row['message'],'checked_at'=>$checked,'sources'=>$sources];
    if($receipt['count']!==count($sources)||!vp3_public_research_result_valid_v1($data,$kind)
        ||strtotime($checked)>time())throw new RuntimeException('Direct research sources changed.',409);
    $brief=$plan['brief_v1']??null;
    if($brief!==null&&!vp3_public_research_brief_valid_v1($brief,$data,$publicPlan))throw new RuntimeException('The research brief changed.',409);
    $result=['reference'=>$reference,'kind'=>$kind,'title'=>$publicPlan[$kind],'focus'=>$kind==='artist'?$publicPlan['focus']:'topic',
        'body'=>$row['message'],'checked_at'=>$checked,'status'=>$receipt['status'],'delivery'=>'chat',
        'origin'=>['conversation_id'=>$cid,'message_id'=>$reference['message_id']],
        'sources'=>$sources,'brief'=>$brief,'tool_receipt'=>$receipt,'_source_ref'=>'chat:'.$reference['message_id'],'_source_revision'=>'',
        '_request_id'=>$userMessage,'_request_hash'=>hash('sha256',$request)];
    $result['result_hash']=vp3_media_research_hash_v1(['research-result-v1',$scope['owner_user_id'],$scope['agent_id'],$reference,$cid,$userMessage,$request,$publicPlan,$data,$receipt,$brief]);
    return $result;
}

function vp3_media_research_current_source_v1(PDO $pdo,array $scope,array $result): ?array
{
    if($result['reference']['kind']==='chat')return null;
    $coverage=[];$sourceScope=$scope;$sourceScope['conversation_id']=$result['origin']['conversation_id'];
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $sources=str_starts_with($result['_source_ref'],'native-artist-interest:')
        ?vp3_initiative_native_music_evidence_v1($pdo,$sourceScope,$now,[$result['_source_ref']],$coverage,true)
        :vp3_initiative_research_evidence_v1($pdo,$sourceScope,$now,[$result['_source_ref']],$coverage);
    $source=$sources[$result['_source_ref']]??null;
    if(!is_array($source)||($source['revision']??null)!==$result['_source_revision'])throw new RuntimeException('The research source or its permission changed. Open a current result.',409);
    return $source;
}

function vp3_media_research_title_v1(array $result,?array $source,?array $provenance): string
{
    $title=$result['title']!==''?$result['title']:($source['title']??$provenance['title']??'');
    if(!is_string($title)||!vp3_topic_research_subject_valid_v1($title))throw new RuntimeException('Research subject is unavailable.',409);
    if($result['reference']['kind']==='initiative'){
        $hash=hash('sha256',mb_strtolower($title));
        if(!in_array($result['_source_ref'],[$result['kind'].'-interest:'.$hash,'native-artist-interest:'.$hash],true))throw new RuntimeException('Research subject identity changed.',409);
    }
    return $title;
}

/** Capture only after a fresh eligible source read and an explicit save. */
function vp3_media_research_provenance_v1(PDO $pdo,array $scope,array $result,?array $source): array
{
    $proof=['version'=>1,'reference'=>$result['reference'],'result_hash'=>$result['result_hash'],
        'origin_conversation_id'=>$result['origin']['conversation_id'],'source_ref'=>$result['_source_ref'],
        'source_revision'=>$result['_source_revision'],'title'=>vp3_media_research_title_v1($result,$source,null)];
    if($result['reference']['kind']==='chat')return $proof+['family'=>'chat','request_id'=>$result['_request_id'],'request_hash'=>$result['_request_hash']];
    if(str_starts_with($result['_source_ref'],'native-artist-interest:')){
        require_once __DIR__.'/agent-initiative-native-music-v1.php';
        $grant=vp3_native_music_research_grant_v1($pdo,$scope['owner_user_id']);
        if($grant==='')throw new RuntimeException('Native research consent changed.',403);
        $identity=$source['archive_identity']??null;
        if(!is_array($identity)||!is_int($identity['workspace_id']??null)||$identity['workspace_id']<1
            ||!is_int($identity['artist_user_id']??null)||$identity['artist_user_id']<1)throw new RuntimeException('The native research identity is unavailable.',409);
        $q=$pdo->prepare("SELECT w.id AS workspace_id,w.artist_user_id,p.username,u.display_name
            FROM artist_workspaces_v181 w JOIN users u ON u.id=w.artist_user_id AND u.is_active=1
            JOIN user_profiles p ON p.user_id=u.id AND p.is_public=1 AND p.username<>''
            WHERE w.id=? AND w.artist_user_id=? LIMIT 2");
        $q->execute([$identity['workspace_id'],$identity['artist_user_id']]);
        $matches=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $artist){
            if(trim((string)$artist['display_name'])===$proof['title']&&url('/'.rawurlencode((string)$artist['username']))===($source['url']??null))$matches[]=$artist;
        }
        if(count($matches)!==1)throw new RuntimeException('The public artist identity changed.',409);
        return $proof+['family'=>'native','grant_hash'=>hash('sha256',$grant),'workspace_id'=>(int)$matches[0]['workspace_id'],'artist_user_id'=>(int)$matches[0]['artist_user_id']];
    }
    $q=$pdo->prepare('SELECT policy_version,accepted_at FROM agent_connection_youtube_consent_v1 WHERE owner_user_id=?');$q->execute([$scope['owner_user_id']]);$consent=$q->fetch(PDO::FETCH_ASSOC);
    if(!$consent||!agent_connection_youtube_enabled_v1()||!agent_connection_youtube_consent_v1($pdo,$scope['owner_user_id'])
        ||!vp3_youtube_research_enabled_v1($pdo,$scope['owner_user_id'],$result['kind']))throw new RuntimeException('YouTube research consent changed.',403);
    parse_str((string)parse_url((string)($source['url']??''),PHP_URL_QUERY),$query);$sourceChat=filter_var($query['conversation_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($sourceChat===false)throw new RuntimeException('The research source Chat is unavailable.',409);
    vp3_media_research_origin_v1($pdo,$scope,$sourceChat);
    $watchBound=(int)($source['interest']['search_count']??0)<2||($source['interest']['basis']??null)==='viewing';$capture='';
    if($watchBound){
        require_once __DIR__.'/agent-connection-youtube-playback-v1.php';
        $capture=vp3_youtube_watch_research_enabled_v1($pdo,$scope['owner_user_id'])?vp3_youtube_capture_key_v1($pdo,$scope['owner_user_id']):'';
        if($capture==='')throw new RuntimeException('Viewing research consent changed.',403);
    }
    return $proof+['family'=>'youtube','kind'=>$result['kind'],'policy_version'=>$consent['policy_version'],'consent_at'=>(int)$consent['accepted_at'],
        'source_conversation_id'=>$sourceChat,'watch_capture_hash'=>$capture===''?'':hash('sha256',$capture)];
}

/** A bookmark may outlive ordinary interest aging; it cannot revive revoked
 * consent, removed source Chats, a private artist, or changed result bytes. */
function vp3_media_research_provenance_current_v1(PDO $pdo,array $scope,array $result,array $row): array
{
    $proof=vp3_media_research_json_v1((string)$row['provenance_json']);
    $extra=match($proof['family']??null){'chat'=>['request_id','request_hash'],'native'=>['grant_hash','workspace_id','artist_user_id'],
        'youtube'=>['kind','policy_version','consent_at','source_conversation_id','watch_capture_hash'],default=>[]};
    $fields=['version','reference','result_hash','origin_conversation_id','source_ref','source_revision','title','family',...$extra];
    if(!$extra||count($proof)!==count($fields)||array_diff(array_keys($proof),$fields)
        ||!is_string($proof['title']??null)||!vp3_topic_research_subject_valid_v1($proof['title'])
        ||($result['title']!==''&&$proof['title']!==$result['title']))throw new RuntimeException('Saved research access provenance changed.',409);
    if(($proof['version']??null)!==1||($proof['reference']??null)!==$result['reference']
        ||($proof['result_hash']??null)!==$result['result_hash']||$row['result_hash']!==$result['result_hash']
        ||($proof['origin_conversation_id']??null)!==$result['origin']['conversation_id']
        ||(int)$row['origin_conversation_id']!==$result['origin']['conversation_id']
        ||($proof['source_ref']??null)!==$result['_source_ref']||($proof['source_revision']??null)!==$result['_source_revision'])throw new RuntimeException('Saved research evidence changed.',409);
    $family=$proof['family']??null;
    if($result['reference']['kind']==='chat'){
        if($family!=='chat'||($proof['request_id']??null)!==$result['_request_id']||($proof['request_hash']??null)!==$result['_request_hash'])throw new RuntimeException('Saved research request changed.',409);
    }elseif(str_starts_with($result['_source_ref'],'native-artist-interest:')){
        require_once __DIR__.'/agent-initiative-native-music-v1.php';$grant=vp3_native_music_research_grant_v1($pdo,$scope['owner_user_id']);
        if($family!=='native'||$grant===''||($proof['grant_hash']??null)!==hash('sha256',$grant)
            ||!is_int($proof['workspace_id']??null)||$proof['workspace_id']<1||!is_int($proof['artist_user_id']??null)||$proof['artist_user_id']<1
            ||($scope['agent_id']>0&&(!function_exists('user_data_policy_can_use_v236')||!user_data_policy_can_use_v236($pdo,$scope['principal'],$scope['owner_user_id'],'knowledge','playback-history',false))))throw new RuntimeException('Native research permission changed.',403);
        $q=$pdo->prepare("SELECT 1 FROM artist_workspaces_v181 w JOIN users u ON u.id=w.artist_user_id AND u.is_active=1
            JOIN user_profiles p ON p.user_id=u.id AND p.is_public=1 AND p.username<>'' WHERE w.id=? AND w.artist_user_id=?");
        $q->execute([$proof['workspace_id']??0,$proof['artist_user_id']??0]);if(!$q->fetchColumn())throw new RuntimeException('The public artist is unavailable.',403);
    }else{
        $q=$pdo->prepare('SELECT policy_version,accepted_at FROM agent_connection_youtube_consent_v1 WHERE owner_user_id=?');$q->execute([$scope['owner_user_id']]);$consent=$q->fetch(PDO::FETCH_ASSOC);
        if($family!=='youtube'||($proof['kind']??null)!==$result['kind']||!$consent
            ||($proof['policy_version']??null)!==$consent['policy_version']||($proof['consent_at']??null)!==(int)$consent['accepted_at']
            ||!agent_connection_youtube_enabled_v1()||!agent_connection_youtube_consent_v1($pdo,$scope['owner_user_id'])
            ||!vp3_youtube_research_enabled_v1($pdo,$scope['owner_user_id'],$result['kind']))throw new RuntimeException('YouTube research permission changed.',403);
        if(!is_int($proof['source_conversation_id']??null)||$proof['source_conversation_id']<1)throw new RuntimeException('Research source Chat changed.',409);
        vp3_media_research_origin_v1($pdo,$scope,$proof['source_conversation_id']);
        $capture=$proof['watch_capture_hash']??null;if(!is_string($capture)||($capture!==''&&!preg_match('/\A[a-f0-9]{64}\z/D',$capture)))throw new RuntimeException('Viewing research evidence changed.',409);
        if($capture!==''){
            require_once __DIR__.'/agent-connection-youtube-playback-v1.php';$current=vp3_youtube_capture_key_v1($pdo,$scope['owner_user_id']);
            if(!vp3_youtube_watch_research_enabled_v1($pdo,$scope['owner_user_id'])||$current===''||!hash_equals($capture,hash('sha256',$current)))throw new RuntimeException('Viewing research permission changed.',403);
        }
    }
    vp3_media_research_title_v1($result,null,$proof);
    return $proof;
}

function vp3_media_research_load_v1(PDO $pdo,array $scope,array $reference,bool $forceCurrent=false,bool $removedReceipt=false): array
{
    $reference=vp3_media_research_reference_v1($reference);
    if($reference['kind']==='reminder'){
        require_once __DIR__.'/agent-media-research-reminders-v1.php';
        $q=$pdo->prepare('SELECT * FROM agent_reminders_v1 WHERE id=? AND owner_user_id=?');$q->execute([$reference['reminder_id'],$scope['owner_user_id']]);$reminder=$q->fetch(PDO::FETCH_ASSOC);
        if(!$reminder)throw new RuntimeException('This research reminder is unavailable.',404);
        $origin=vp3_media_research_reminder_proof_v1($pdo,$reminder);
        if($origin===null||$origin['agent_id']!==$scope['agent_id']||!is_array($origin['provenance']??null))throw new RuntimeException('Research reminder authority changed.',403);
        vp3_media_research_origin_v1($pdo,$scope,$origin['conversation_id']);
        $loaded=vp3_media_research_bound_load_v1($pdo,$scope,$origin['reference'],$origin['result_hash'],$origin['provenance']);
        $loaded['display_reference']=$reference;
        return $loaded;
    }
    $saved=vp3_media_research_saved_row_v1($pdo,$scope,$reference);
    if($reference['kind']==='saved'){
        if(!$saved||((int)$saved['saved']!==1&&!$removedReceipt))throw new RuntimeException('This saved research item is unavailable.',404);
        $reference=vp3_media_research_saved_reference_v1($saved);
    }
    $result=$reference['kind']==='initiative'?vp3_media_research_initiative_v1($pdo,$scope,$reference):vp3_media_research_chat_v1($pdo,$scope,$reference);
    $proof=null;$source=null;
    if($saved&&((int)$saved['saved']===1||$removedReceipt)&&!$forceCurrent)$proof=vp3_media_research_provenance_current_v1($pdo,$scope,$result,$saved);
    else $source=vp3_media_research_current_source_v1($pdo,$scope,$result);
    $result['title']=vp3_media_research_title_v1($result,$source,$proof);
    return ['result'=>$result,'saved'=>$saved,'source'=>$source,'provenance'=>$proof];
}

/** Internal historical-source proof for an explicit reminder. Only original
 * canonical references are accepted; a reminder cannot recursively grant one. */
function vp3_media_research_bound_load_v1(PDO $pdo,array $scope,array $reference,string $resultHash,array $provenance): array
{
    $reference=vp3_media_research_reference_v1($reference);
    if(!in_array($reference['kind'],['initiative','chat'],true))throw new RuntimeException('Research origin must be an exact canonical result.',409);
    $result=$reference['kind']==='initiative'?vp3_media_research_initiative_v1($pdo,$scope,$reference):vp3_media_research_chat_v1($pdo,$scope,$reference);
    vp3_media_research_assert_hash_v1($result,$resultHash);
    $row=['provenance_json'=>json_encode($provenance,JSON_THROW_ON_ERROR),'result_hash'=>$resultHash,'origin_conversation_id'=>$result['origin']['conversation_id']];
    $proof=vp3_media_research_provenance_current_v1($pdo,$scope,$result,$row);
    $result['title']=vp3_media_research_title_v1($result,null,$proof);
    return ['result'=>$result,'saved'=>vp3_media_research_saved_row_v1($pdo,$scope,$reference),'source'=>null,'provenance'=>$proof];
}

/** No write and no implicit bookmark: capture is called only by a server-side
 * explicit timed-revisit writer, which stores it in its canonical receipt. */
function vp3_media_research_capture_v1(PDO $pdo,array $user,int $agent,int $cid,array $reference,string $resultHash): array
{
    $reference=vp3_media_research_reference_v1($reference);
    if($reference['kind']==='reminder')throw new RuntimeException('Edit the existing reminder instead of nesting it.',422);
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$cid,$reference,$resultHash):array{
        $scope=vp3_media_research_scope_v1($pdo,$user,$agent,$cid);$loaded=vp3_media_research_load_v1($pdo,$scope,$reference);
        vp3_media_research_assert_hash_v1($loaded['result'],$resultHash);
        $proof=$loaded['provenance']??vp3_media_research_provenance_v1($pdo,$scope,$loaded['result'],$loaded['source']);
        $fresh=vp3_media_research_bound_load_v1($pdo,$scope,$loaded['result']['reference'],$resultHash,$proof);
        return ['reference'=>$fresh['result']['reference'],'result_hash'=>$resultHash,'provenance'=>$fresh['provenance']];
    });
}

function vp3_media_research_read_bound_v1(PDO $pdo,array $user,int $agent,int $cid,array $reference,string $resultHash,array $provenance): array
{
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$cid,$reference,$resultHash,$provenance):array{
        $scope=vp3_media_research_scope_v1($pdo,$user,$agent,$cid);$loaded=vp3_media_research_bound_load_v1($pdo,$scope,$reference,$resultHash,$provenance);
        $scope=vp3_media_research_scope_v1($pdo,$scope['user'],$agent,$cid);
        $fresh=vp3_media_research_bound_load_v1($pdo,$scope,$reference,$resultHash,$provenance);
        return vp3_media_research_project_v1($pdo,$scope,$fresh);
    });
}

function vp3_media_research_project_v1(PDO $pdo,array $scope,array $loaded): array
{
    $result=$loaded['result'];$saved=$loaded['saved'];
    $sources=array_map(static fn(array $row):array=>array_intersect_key($row,array_flip(['source','title','url','coverage','checked_at'])),$result['sources']);
    return ['protocol'=>VP3_MEDIA_RESEARCH_PROTOCOL_V1,'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$scope['agent_id'],
        'conversation_id'=>$scope['conversation_id'],'reference'=>$loaded['display_reference']??$result['reference'],'result_hash'=>$result['result_hash'],
        'kind'=>$result['kind'],'title'=>$result['title'],'focus'=>$result['focus'],'body'=>$result['body'],
        'checked_at'=>$result['checked_at'],'status'=>$result['status'],'delivery'=>$result['delivery'],'origin'=>$result['origin'],
        'sources'=>$sources,'brief'=>$result['brief'],'tool_receipt'=>$result['tool_receipt'],
        'research_canvas_v1'=>['kind'=>$result['kind'],'title'=>$result['title'],'status'=>$result['status'],'checked_at'=>$result['checked_at'],'sources'=>$sources],
        'saved'=>['id'=>$saved['id']??null,'revision'=>(int)($saved['revision']??0),'saved'=>$saved!==null&&(int)$saved['saved']===1],
        'capabilities'=>['save'=>vp3_media_research_ready_v1($pdo),'followup'=>!isset($loaded['display_reference'])]];
}

function vp3_media_research_read_v1(PDO $pdo,array $user,int $agent,int $cid,array $reference): array
{
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$cid,$reference):array{
        $scope=vp3_media_research_scope_v1($pdo,$user,$agent,$cid);$loaded=vp3_media_research_load_v1($pdo,$scope,$reference);
        $projection=vp3_media_research_project_v1($pdo,$scope,$loaded);
        $scope=vp3_media_research_scope_v1($pdo,$scope['user'],$agent,$cid);
        $fresh=vp3_media_research_load_v1($pdo,$scope,$reference);vp3_media_research_assert_hash_v1($fresh['result'],$projection['result_hash']);
        return vp3_media_research_project_v1($pdo,$scope,$fresh);
    });
}

function vp3_media_research_assert_hash_v1(array $research,string $hash): void
{
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$hash)||!is_string($research['result_hash']??null)||!hash_equals($research['result_hash'],$hash))throw new RuntimeException('The research result changed. Open it again before continuing.',409);
}

function vp3_media_research_chat_reference_v1(PDO $pdo,array $user,int $agent,int $cid,int $messageId): ?array
{
    try{$result=vp3_media_research_read_v1($pdo,$user,$agent,$cid,['kind'=>'chat','message_id'=>$messageId]);}
    catch(RuntimeException){return null;}
    return array_intersect_key($result,array_flip(['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash']));
}

function vp3_media_research_cursor_v1(array $scope,string $view,string $query,?string $cursor): ?array
{
    if($cursor===null||$cursor==='')return null;
    if(strlen($cursor)>1600||!preg_match('/\A[A-Za-z0-9_-]+\z/D',$cursor))throw new RuntimeException('Invalid research library cursor.',422);
    $json=base64_decode(strtr($cursor,'-_','+/'),true);$value=is_string($json)?vp3_media_research_json_v1($json):[];
    $binding=vp3_media_research_hash_v1([$scope['owner_user_id'],$scope['agent_id'],$scope['conversation_id'],$view,$query]);
    if(($value['version']??null)!==1||($value['binding']??null)!==$binding||!is_string($value['at']??null)
        ||!preg_match($view==='saved'?'/\A[0-9]{1,16}\z/D':'/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',$value['at'])
        ||!in_array($value['kind']??null,$view==='saved'?['saved']:['initiative','chat'],true)
        ||($view==='saved'?(!is_string($value['id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$value['id'])):(!is_int($value['id']??null)||$value['id']<1)))throw new RuntimeException('This research library cursor belongs to another view.',422);
    return $value;
}

/** Bounded keyset pagination; filtering never consumes an unreturned result. */
function vp3_media_research_list_v1(PDO $pdo,array $user,int $agent,int $cid,string $view='recent',?string $cursor=null,int $limit=20,string $query=''): array
{
    if(!in_array($view,['recent','saved'],true)||$limit<1||$limit>20||mb_strlen($query)>120||preg_match('/[\x00-\x1f\x7f]/',$query))throw new RuntimeException('Choose a valid research library view.',422);
    $query=trim($query);
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$cid,$view,$cursor,$limit,$query):array{
        $scope=vp3_media_research_scope_v1($pdo,$user,$agent,$cid);$after=vp3_media_research_cursor_v1($scope,$view,$query,$cursor);
        $uid=$scope['owner_user_id'];$params=[];$batch=100;
        if($view==='saved'){
            if(!vp3_media_research_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable the research library.',503);
            $base="SELECT 'saved' AS source_kind,id AS source_id,updated_at AS sort_at FROM media_research_saved_v1 WHERE owner_user_id=? AND agent_id=? AND saved=1";$params=[$uid,$agent];
        }else{
            $json=static function(string $path)use($pdo):string{
                $value="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$path')";
                return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?$value:'JSON_UNQUOTE('.$value.')';
            };
            $tool=$json('$.tool');$primary=$json('$.primary');
            $base="SELECT 'initiative' AS source_kind,r.id AS source_id,a.completed_at AS sort_at
                FROM agent_workflow_runs r JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
                    AND a.sequence_no=1 AND a.action_key='initiative.prepare' AND a.status='completed'
                WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=? AND r.capability_key='initiative.prepare' AND r.status='completed'
                    AND r.workflow_type='initiative' AND r.source_kind='agent_initiative' AND r.execution_target='cloud'
                    AND $tool IN ('artist.research','topic.research')
                    AND ($primary LIKE 'native-artist-interest:%' OR $primary LIKE 'artist-interest:%' OR $primary LIKE 'topic-interest:%')
                UNION ALL SELECT 'chat' AS source_kind,m.id AS source_id,m.created_at AS sort_at
                FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
                WHERE c.user_id=? AND CAST(COALESCE(c.user_agent_id,0) AS CHAR)=? AND m.role='assistant' AND m.user_id IS NULL
                    AND (m.context_json LIKE '%\"artist_research_v1\"%' OR m.context_json LIKE '%\"topic_research_v1\"%')";
            $params=[$uid,$agent,$uid,$agent];
        }
        $where='';
        if($after!==null){$where=' WHERE (sort_at<? OR (sort_at=? AND source_kind<?) OR (sort_at=? AND source_kind=? AND source_id<?))';
            array_push($params,$after['at'],$after['at'],$after['kind'],$after['at'],$after['kind'],$after['id']);}
        $statement=$pdo->prepare('SELECT * FROM ('.$base.') research'.$where.' ORDER BY sort_at DESC,source_kind DESC,source_id DESC LIMIT '.$batch);
        $statement->execute($params);$rows=$statement->fetchAll(PDO::FETCH_ASSOC);$items=[];$last=null;$used=0;
        foreach($rows as $row){
            ++$used;$last=['version'=>1,'binding'=>vp3_media_research_hash_v1([$uid,$agent,$cid,$view,$query]),
                'at'=>(string)$row['sort_at'],'kind'=>$row['source_kind'],'id'=>$view==='saved'?$row['source_id']:(int)$row['source_id']];
            $reference=$view==='saved'?['kind'=>'saved','id'=>$row['source_id']]:['kind'=>$row['source_kind'],$row['source_kind']==='initiative'?'run_id':'message_id'=>(int)$row['source_id']];
            try{$loaded=vp3_media_research_load_v1($pdo,$scope,$reference);}
            catch(RuntimeException $error){if($error instanceof PDOException)throw $error;if(in_array($error->getCode(),[403,404,409],true))continue;throw $error;}
            $entry=vp3_media_research_project_v1($pdo,$scope,$loaded);
            if($query!==''&&mb_stripos($entry['title'].' '.$entry['body'],$query)===false)continue;
            $items[]=$entry;if(count($items)===$limit)break;
        }
        $more=$last!==null&&($used<count($rows)||count($rows)===$batch);
        $next=$more?rtrim(strtr(base64_encode(json_encode($last,JSON_THROW_ON_ERROR)),'+/','-_'),'='):null;
        $scope=vp3_media_research_scope_v1($pdo,$scope['user'],$agent,$cid);$verified=[];
        // A later candidate can change a grant or an originating Chat while a
        // page is assembled. Revalidate the completed page before disclosure.
        foreach($items as $entry){
            try{
                $fresh=vp3_media_research_load_v1($pdo,$scope,$entry['reference']);
                vp3_media_research_assert_hash_v1($fresh['result'],$entry['result_hash']);
                $current=vp3_media_research_project_v1($pdo,$scope,$fresh);
                if($view==='saved'&&!$current['saved']['saved'])continue;
                $verified[]=$current;
            }catch(RuntimeException $error){if($error instanceof PDOException)throw $error;if(in_array($error->getCode(),[403,404,409],true))continue;throw $error;}
        }
        return ['protocol'=>VP3_MEDIA_RESEARCH_PROTOCOL_V1,'owner_user_id'=>$uid,'agent_id'=>$agent,'conversation_id'=>$cid,
            'view'=>$view,'query'=>$query,'items'=>$verified,'next_cursor'=>$next];
    });
}

function vp3_media_research_save_v1(PDO $pdo,array $user,int $agent,int $cid,array $reference,string $resultHash,int $expectedRevision,string $requestId,bool $saved=true): array
{
    $reference=vp3_media_research_reference_v1($reference);
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$resultHash)||$expectedRevision<0||$expectedRevision>9007199254740990
        ||!preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/D',$requestId))throw new RuntimeException('Choose the current research result and request identity.',422);
    if($pdo->inTransaction())throw new RuntimeException('Research saving requires its own owner transaction.',409);
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$cid,$reference,$resultHash,$expectedRevision,$requestId,$saved):array{
        if(!vp3_media_research_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable the research library.',503);
        return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$agent,$cid,$reference,$resultHash,$expectedRevision,$requestId,$saved):array{
            $owner=(int)($user['id']??0);$lock=$pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo));$lock->execute([$owner]);
            if(!$lock->fetchColumn())throw new RuntimeException('Research account access changed.',403);
            $scope=vp3_media_research_scope_v1($pdo,$user,$agent,$cid,true);$requestKey=hash('sha256',strtolower($requestId));
            $requestHash=vp3_media_research_hash_v1([$agent,$cid,$reference,$resultHash,$expectedRevision,$saved]);
            $q=$pdo->prepare('SELECT * FROM media_research_requests_v1 WHERE owner_user_id=? AND request_key=?');$q->execute([$owner,$requestKey]);$prior=$q->fetch(PDO::FETCH_ASSOC);
            if($prior){
                if((int)$prior['agent_id']!==$agent||(int)$prior['conversation_id']!==$cid||!hash_equals($prior['request_hash'],$requestHash))throw new RuntimeException('That research request was already used for a different choice.',409);
                $q=$pdo->prepare('SELECT * FROM media_research_saved_v1 WHERE id=? AND owner_user_id=? AND agent_id=?');$q->execute([$prior['saved_id'],$owner,$agent]);$row=$q->fetch(PDO::FETCH_ASSOC);
                if(!$row)throw new RuntimeException('The saved research request is no longer available.',409);
                $loaded=vp3_media_research_load_v1($pdo,$scope,vp3_media_research_saved_reference_v1($row),false,true);vp3_media_research_assert_hash_v1($loaded['result'],$resultHash);
                if($reference['kind']==='reminder'){
                    $reminder=vp3_media_research_load_v1($pdo,$scope,$reference);vp3_media_research_assert_hash_v1($reminder['result'],$resultHash);
                    $loaded['display_reference']=$reference;
                }
                return ['research'=>vp3_media_research_project_v1($pdo,$scope,$loaded),'replayed'=>true];
            }
            $loaded=vp3_media_research_load_v1($pdo,$scope,$reference);$row=$loaded['saved'];$result=$loaded['result'];
            vp3_media_research_assert_hash_v1($result,$resultHash);
            if((int)($row['revision']??0)!==$expectedRevision)throw new RuntimeException('The saved research choice changed. Refresh it before continuing.',409);
            $proof=$row?vp3_media_research_json_v1($row['provenance_json']):null;
            if($saved&&(!$row||(int)$row['saved']!==1)){
                if($reference['kind']==='reminder')$proof=$loaded['provenance'];
                else{
                    $fresh=vp3_media_research_load_v1($pdo,$scope,$result['reference'],true);vp3_media_research_assert_hash_v1($fresh['result'],$resultHash);
                    $proof=vp3_media_research_provenance_v1($pdo,$scope,$fresh['result'],$fresh['source']);
                }
            }
            if(!$saved&&!$row)throw new RuntimeException('This research result has not been saved.',409);
            $id=$row['id']??bin2hex(random_bytes(16));$now=time();$revision=$expectedRevision+1;
            if($row){
                $q=$pdo->prepare('UPDATE media_research_saved_v1 SET result_hash=?,provenance_json=?,revision=?,saved=?,updated_at=? WHERE id=? AND owner_user_id=? AND agent_id=? AND revision=?');
                $q->execute([$resultHash,json_encode($proof,JSON_THROW_ON_ERROR),$revision,$saved?1:0,$now,$id,$owner,$agent,$expectedRevision]);
                if($q->rowCount()!==1)throw new RuntimeException('The research library changed during saving.',409);
            }else{
                $original=$result['reference'];$q=$pdo->prepare('INSERT INTO media_research_saved_v1 (id,owner_user_id,agent_id,reference_key,source_kind,source_id,result_hash,origin_conversation_id,provenance_json,revision,saved,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $q->execute([$id,$owner,$agent,vp3_media_research_hash_v1($original),$original['kind'],$original[$original['kind']==='initiative'?'run_id':'message_id'],
                    $resultHash,$result['origin']['conversation_id'],json_encode($proof,JSON_THROW_ON_ERROR),$revision,1,$now,$now]);
            }
            $pdo->prepare('INSERT INTO media_research_requests_v1 (owner_user_id,request_key,agent_id,conversation_id,request_hash,saved_id,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$owner,$requestKey,$agent,$cid,$requestHash,$id,$now]);
            $current=vp3_media_research_load_v1($pdo,$scope,$result['reference'],false,!$saved);vp3_media_research_assert_hash_v1($current['result'],$resultHash);
            if($reference['kind']==='reminder'){
                $reminder=vp3_media_research_load_v1($pdo,$scope,$reference);vp3_media_research_assert_hash_v1($reminder['result'],$resultHash);
                $current['display_reference']=$reference;
            }
            return ['research'=>vp3_media_research_project_v1($pdo,$scope,$current),'replayed'=>false];
        });
    });
}
