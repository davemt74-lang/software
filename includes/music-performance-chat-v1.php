<?php
declare(strict_types=1);

require_once __DIR__.'/music-performance-v1.php';
require_once __DIR__.'/agent-tool-receipts-v1.php';

/** A transport routing hint, not a replacement for model planning or authority. */
function vp3_music_performance_request_v1(string $query): bool
{
    if(strlen($query)>24000||!mb_check_encoding($query,'UTF-8'))return false;
    $text=trim(preg_replace('/\s+/u',' ',$query)??'');
    if(preg_match('/\b(?:personal listening history|my listening history|what (?:did|have) I (?:play|listen)|tutorial|hypothetical|imagine|build|implement|how (?:do|can|would) (?:I|you))\b/iu',$text))return false;
    return preg_match('/\bworkspace\b/iu',$text)===1
        &&preg_match('/\b(?:performance|listening (?:report|totals|analytics)|qualified plays|listening time)\b/iu',$text)===1
        &&preg_match('/\A(?:(?:please|can you|could you|would you)\s+)*(?:show|open|read|give|check|report|summarize|what|how (?:is|are|many|much))\b/iu',$text)===1;
}

/** Preserve explicit selectors; unsupported combinations never become defaults. */
function vp3_music_performance_plan_v1(array $candidate,string $query): array
{
    $allowed=['operation','ids','workspace_id','workspace','view','period','start_date','end_date','timezone','channel','traffic','recording_id','album_id','site_id'];
    if(array_diff(array_keys($candidate),$allowed)||($candidate['operation']??null)!=='music_performance_read'||($candidate['ids']??null)!==['music.performance.read'])
        throw new InvalidArgumentException('Invalid Music Workspace performance plan.');
    $plan=['operation'=>'music_performance_read','ids'=>['music.performance.read']];
    if(array_key_exists('workspace_id',$candidate))$plan['workspace_id']=music_analytics_v1_integer($candidate['workspace_id'],1,2147483647);
    if(array_key_exists('workspace',$candidate)){
        $name=$candidate['workspace'];
        if(!is_string($name)||trim($name)===''||mb_strlen($name)>190||!mb_check_encoding($name,'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$name))throw new InvalidArgumentException('Choose one exact workspace name.');
        $plan['workspace']=trim($name);
    }
    if(isset($plan['workspace_id'],$plan['workspace']))throw new InvalidArgumentException('Choose one exact workspace selector.');
    $view=$candidate['view']??'dated';
    if(!in_array($view,['dated','totals'],true))throw new InvalidArgumentException('Choose a supported performance view.');
    $plan['view']=$view;$plan['channel']=$candidate['channel']??'all';$plan['traffic']=$candidate['traffic']??'audience';
    if(!in_array($plan['channel'],$view==='dated'?['all','native','provider','legacy']:['all','native','provider'],true)||!in_array($plan['traffic'],['all','audience','tests'],true))throw new InvalidArgumentException('Choose supported report filters.');
    if($view==='totals'){
        if(array_intersect(array_keys($candidate),['period','start_date','end_date','timezone','recording_id','album_id','site_id']))throw new InvalidArgumentException('All-time workspace totals do not accept dated or song filters.');
        return $plan;
    }
    $plan['period']=$candidate['period']??'30d';
    if(!in_array($plan['period'],['7d','30d','90d','custom'],true))throw new InvalidArgumentException('Choose a supported report period.');
    foreach(['start_date','end_date'] as $key)if(array_key_exists($key,$candidate)){
        if(!is_string($candidate[$key])||!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D',$candidate[$key]))throw new InvalidArgumentException('Choose valid absolute dates.');
        $plan[$key]=$candidate[$key];
    }
    if(($plan['period']==='custom')!==isset($plan['start_date'],$plan['end_date'])||($plan['period']!=='custom'&&(isset($plan['start_date'])||isset($plan['end_date']))))throw new InvalidArgumentException('Custom reports require both absolute dates.');
    if(array_key_exists('timezone',$candidate)){
        if(!is_string($candidate['timezone'])||!in_array($candidate['timezone'],DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true))throw new InvalidArgumentException('Choose a supported reporting timezone.');
        $plan['timezone']=$candidate['timezone'];
    }
    $plan['recording_id']=music_analytics_v1_uuid($candidate['recording_id']??'');
    $plan['album_id']=music_analytics_v1_integer($candidate['album_id']??0,0,2147483647);
    $plan['site_id']=music_analytics_v1_uuid($candidate['site_id']??'');
    if(($plan['channel']==='legacy'&&$plan['traffic']!=='all')||($plan['site_id']!==''&&!in_array($plan['channel'],['all','provider'],true)))throw new InvalidArgumentException('These report filters cannot be combined.');
    return $plan;
}

function vp3_music_performance_chat_principal_v1(array $scope,array $principal): void
{
    if(($principal['kind']??null)!==($scope['principal']['kind']??null)||(int)($principal['agent_id']??0)!==$scope['agent_id']
        ||($scope['agent_id']>0&&(int)($principal['owner_user_id']??0)!==$scope['owner_user_id']))
        vp3_music_performance_error_v1('permission_denied',403,'Use the current owner Agent in a private Chat.');
}

function vp3_music_performance_chat_reference_v1(array $projectionOrMarker): array
{ return vp3_music_performance_marker_v1($projectionOrMarker); }

function vp3_music_performance_chat_blocked_v1(string $operation='read',bool $clarify=false,string $answer=''): array
{
    return ['answer'=>$answer!==''?$answer:($clarify?'Choose one exact Music Workspace and the reporting period.':'This private workspace report is unavailable with your current access.'),
        'sources'=>[],'actions'=>[],'music_performance_v1'=>null,
        'tool_receipt'=>vp3_tool_receipt_v1('music.performance.read',$operation,$clarify?'clarification_required':'blocked')];
}

/** Deterministic presentation of measured evidence, with no model inference. */
function vp3_music_performance_chat_tool_v1(array $performance,string $operation='read',?array $proof=null,bool $replayed=false): array
{
    $summary=$performance['summary'];
    $window=$performance['view']==='dated'
        ?$performance['selectors']['start_date'].' through '.$performance['selectors']['end_date'].' ('.$performance['selectors']['timezone'].')'
        :'all retained measured history';
    $seconds=intdiv($summary['listening_ms'],1000);$duration=$seconds>=60?intdiv($seconds,60).' min '.($seconds%60).' sec':$seconds.' sec';
    $answer=$performance['workspace']['name'].' — '.$window.': '.number_format($summary['qualified_plays']).' qualified plays, '.number_format($summary['starts']).' starts, and '.$duration.' of accepted listening. ';
    $answer.=$performance['view']==='dated'?'Tracks are ranked by accepted listening.':'Tracks are ranked by qualified plays.';
    $answer.=' Source: '.$performance['selectors']['channel'].'; traffic: '.$performance['selectors']['traffic'].'. Snapshot: '.$performance['snapshot_at'].'.';
    if(in_array('unavailable',$performance['availability'],true))$answer.=' Some measurement coverage is unavailable; these figures cover the available evidence.';
    $tool=['answer'=>$answer,'sources'=>[],'actions'=>$performance['actions'],'music_performance_v1'=>vp3_music_performance_chat_reference_v1($performance),
        'tool_receipt'=>vp3_tool_receipt_v1('music.performance.read',$operation,'read_complete'),'replayed'=>$replayed];
    if($proof!==null)$tool['music_performance_review_v1']=$proof;
    return $tool;
}

function vp3_music_performance_chat_project_v1(PDO $pdo,array $user,int $agentId,int $currentCid,array $marker): array
{
    try{
        $marker=vp3_music_performance_chat_reference_v1($marker);
        if($marker['owner_user_id']!==(int)($user['id']??0)||$marker['agent_id']!==$agentId||$marker['conversation_id']!==$currentCid)throw new RuntimeException('Report scope changed.',403);
        return vp3_music_performance_chat_tool_v1(vp3_music_performance_read_v1($pdo,$user,$agentId,$currentCid,$marker['reference'],$marker['result_hash']));
    }catch(Throwable){return vp3_music_performance_chat_blocked_v1();}
}

function vp3_music_performance_chat_execute_v1(PDO $pdo,array $user,array $principal,array $plan,array $context=[]): array
{
    $agent=(int)($principal['agent_id']??0);$cid=(int)($context['conversation_id']??0);$query=$context['query']??null;
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agent,$cid);vp3_music_performance_chat_principal_v1($scope,$principal);
    if(!is_string($query)||trim($query)===''||strlen($query)>24000||($context['query_hash']??null)!==hash('sha256',trim($query))||($context['kind']??null)!=='chat')vp3_music_performance_error_v1('invalid_request',422,'A canonical Chat request is required.');
    if(!vp3_music_performance_ready_v1($pdo))vp3_music_performance_error_v1('upgrade_required',503,'Install the workspace performance upgrade before requesting reports.');
    $identity=vp3_music_performance_identity_v1($scope,[],$context);
    if(($prior=vp3_music_performance_request_row_v1($pdo,$identity['request_key']))!==null){
        vp3_music_performance_request_match_v1($prior,$identity);
        $original=vp3_music_performance_scope_v1($pdo,$user,$agent,(int)$prior['origin_conversation_id']);
        return vp3_music_performance_chat_tool_v1(vp3_music_performance_projection_v1($pdo,$original,$prior),'read',vp3_music_performance_proof_v1($prior),true);
    }
    $plan=vp3_music_performance_plan_v1($plan,$query);
    $workspace=$plan['workspace_id']??0;
    if(isset($plan['workspace'])){
        $q=$pdo->prepare('SELECT id,workspace_name FROM artist_workspaces_v181 WHERE workspace_name=? ORDER BY id');$q->execute([$plan['workspace']]);$matches=[];
        while(($candidate=$q->fetch(PDO::FETCH_ASSOC))!==false){
            if(!hash_equals((string)$candidate['workspace_name'],$plan['workspace']))continue;
            if(!music_analytics_v1_can_view($pdo,$scope['user'],(int)$candidate['id']))continue;
            try{vp3_music_performance_workspace_v1($pdo,$scope,(int)$candidate['id']);$matches[]=(int)$candidate['id'];}catch(MusicAnalyticsV1Exception){}
            if(count($matches)>1)break;
        }
        if(count($matches)!==1)return vp3_music_performance_chat_blocked_v1('report',true,'Choose one exact Music Workspace ID; that workspace name is unavailable or ambiguous.');
        $workspace=$matches[0];
    }
    if($workspace<1)return vp3_music_performance_chat_blocked_v1('report',true);
    $selectors=['workspace_id'=>$workspace,'channel'=>$plan['channel'],'traffic'=>$plan['traffic']];
    if($plan['view']==='dated'){
        if(!isset($plan['timezone'])){
            if(!function_exists('agent_scheduling_schema_ready_v430'))require_once __DIR__.'/agent-scheduling-v430.php';
            if(!function_exists('user_calendar_default_timezone_v1300'))require_once __DIR__.'/user-calendar-v1300.php';
        }
        $zone=$plan['timezone']??user_calendar_default_timezone_v1300($pdo,$scope['user']);
        // The existing preference helper has a documented UTC fallback. It must
        // still satisfy the canonical report grammar; never use PHP's host zone.
        if(!in_array($zone,DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true))$zone='UTC';
        $input=['protocol'=>MUSIC_ANALYTICS_V1_PROTOCOL,'action'=>'report','workspace_id'=>$workspace,'period'=>$plan['period'],'timezone'=>$zone,
            'channel'=>$plan['channel'],'traffic'=>$plan['traffic'],'recording_id'=>$plan['recording_id'],'album_id'=>$plan['album_id'],'site_id'=>$plan['site_id'],'limit'=>20,'offset'=>0];
        foreach(['start_date','end_date'] as $field)if(isset($plan[$field]))$input[$field]=$plan[$field];
        $normalized=music_analytics_v1_filters($input,$context['now_ms']??(int)floor(microtime(true)*1000));
        $selectors=array_intersect_key($normalized,array_flip(['workspace_id','start_date','end_date','timezone','channel','traffic','recording_id','album_id','site_id']));$selectors['period']='custom';
    }
    $result=vp3_music_performance_report_v1($pdo,$user,$agent,$cid,['view'=>$plan['view'],'selectors'=>$selectors],$context);
    return vp3_music_performance_chat_tool_v1($result['performance'],'report',$result['music_performance_review_v1']??null,$result['replayed']);
}

/** One row lock and one callback own both normal persistence and crash recovery. */
function vp3_music_performance_chat_bind_reply_v1(PDO $pdo,array $user,array $principal,int $conversationId,array $toolResult,callable $persistAssistant): array
{
    if($pdo->inTransaction())vp3_music_performance_error_v1('transaction_boundary_required',409,'Bind a report outside an existing transaction.');
    $marker=vp3_music_performance_chat_reference_v1($toolResult);$agent=(int)($principal['agent_id']??0);
    if($marker['owner_user_id']!==(int)($user['id']??0)||$marker['agent_id']!==$agent||$marker['conversation_id']!==$conversationId)vp3_music_performance_error_v1('permission_denied',403,'This report belongs to a different private Chat.');
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agent,$conversationId);vp3_music_performance_chat_principal_v1($scope,$principal);
    vp3_music_performance_begin_v1($pdo);
    try{
        $row=vp3_music_performance_row_v1($pdo,$marker['reference'],true);
        if($row['kind']!=='chat'||(int)$row['origin_conversation_id']!==$conversationId||!hash_equals((string)$row['result_hash'],$marker['result_hash']))vp3_music_performance_error_v1('request_conflict',409,'This report cannot be bound to the selected Chat.');
        $performance=vp3_music_performance_projection_v1($pdo,$scope,$row);
        if($row['assistant_message_id']===null){
            $canonical=vp3_music_performance_chat_tool_v1($performance,'report');
            $id=$persistAssistant($pdo,$canonical,$conversationId,(int)$row['user_message_id']);
            if(!$pdo->inTransaction())throw new LogicException('The report persistence callback changed its transaction.');
            if(!is_int($id)||$id<1)throw new LogicException('The report persistence callback returned no message.');
            $candidate=$row;$candidate['assistant_message_id']=$id;
            vp3_music_performance_authorize_row_v1($pdo,$scope,$candidate);
            $q=$pdo->prepare('UPDATE music_performance_results_v1 SET assistant_message_id=? WHERE id=? AND assistant_message_id IS NULL');$q->execute([$id,$row['id']]);
            if($q->rowCount()!==1)vp3_music_performance_error_v1('request_conflict',409,'The report was already bound.');
            $row=$candidate;
        }
        vp3_music_performance_projection_v1($pdo,$scope,$row);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $performance=vp3_music_performance_projection_v1($pdo,vp3_music_performance_scope_v1($pdo,$user,$agent,$conversationId),$row);
    return ['conversation_id'=>$conversationId,'user_message_id'=>(int)$row['user_message_id'],'assistant_message_id'=>(int)$row['assistant_message_id'],
        'tool_result'=>vp3_music_performance_chat_tool_v1($performance,empty($toolResult['replayed'])?'report':'read',vp3_music_performance_proof_v1($row),!empty($toolResult['replayed']))];
}

function vp3_music_performance_chat_replay_v1(PDO $pdo,array $user,int $agentId,string $requestId,int $requestedConversationId,string $query,?callable $persistAssistant=null): ?array
{
    $key=vp3_music_performance_request_key_v1($requestId);
    if(!vp3_music_performance_ready_v1($pdo))return null;
    $row=vp3_music_performance_request_row_v1($pdo,$key);if(!$row)return null;
    $identity=vp3_music_performance_identity_v1(['owner_user_id'=>(int)($user['id']??0),'agent_id'=>$agentId,'conversation_id'=>(int)$row['origin_conversation_id']],[],
        ['kind'=>'chat','request_id'=>$key,'requested_conversation_id'=>$requestedConversationId,'query_hash'=>hash('sha256',trim($query))]);
    vp3_music_performance_request_match_v1($row,$identity);
    $cid=(int)$row['origin_conversation_id'];$scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$cid);
    $tool=vp3_music_performance_chat_tool_v1(vp3_music_performance_projection_v1($pdo,$scope,$row),'read',vp3_music_performance_proof_v1($row),true);
    if($row['assistant_message_id']===null&&$persistAssistant!==null){
        $bound=vp3_music_performance_chat_bind_reply_v1($pdo,$user,$scope['principal'],$cid,$tool,$persistAssistant);
        return ['state'=>'bound','request_key'=>$key]+$bound;
    }
    return ['state'=>$row['assistant_message_id']===null?'unbound':'bound','request_key'=>$key,'conversation_id'=>$cid,
        'user_message_id'=>(int)$row['user_message_id'],'assistant_message_id'=>$row['assistant_message_id']===null?null:(int)$row['assistant_message_id'],'tool_result'=>$tool];
}
