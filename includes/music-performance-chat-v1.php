<?php
declare(strict_types=1);

require_once __DIR__.'/music-performance-v1.php';
require_once __DIR__.'/agent-tool-receipts-v1.php';

/** A routing hint, never the authorization gate or the model's only vocabulary. */
function vp3_music_performance_request_v1(string $query): bool
{
    $query=trim($query);if($query===''||mb_strlen($query)>6000)return false;
    if(preg_match('/\b(?:hypothetical|imagine|suppose|tutorial|how to|how does|how do|let[’\x27]?s build|build (?:a|the|this)|implement|code (?:a|the)|listening history|songs? I (?:played|heard|listened)|my listening history)\b/iu',$query))return false;
    return preg_match('/\b(?:my|our|workspace|artist|catalog|recording|songs?|tracks?|album)\b/iu',$query)===1
        &&preg_match('/\b(?:performance|analytics|qualified (?:plays?|listens?)|completion|audience|listening totals|all[ -]time (?:plays?|listens?)|how (?:is|are).{0,80}(?:doing|performing))\b/iu',$query)===1;
}

function vp3_music_performance_plan_v1(array $candidate,string $query=''): array
{
    vp3_music_performance_fields_v1($candidate,['operation','ids','view','workspace_id','workspace','period','start_date','end_date','timezone','channel','traffic','recording_id','album_id','site_id']);
    if(($candidate['operation']??null)!=='music_performance_read'||($candidate['ids']??null)!==['music.performance.read'])throw new InvalidArgumentException('Invalid music performance capability.');
    $view=$candidate['view']??'dated';if(!in_array($view,['dated','totals'],true))throw new InvalidArgumentException('Choose dated reports or retained totals.');
    if(isset($candidate['workspace_id'])&&isset($candidate['workspace']))throw new InvalidArgumentException('Choose one exact workspace selector.');
    if(isset($candidate['workspace_id']))music_analytics_v1_integer($candidate['workspace_id'],1,2147483647);
    if(isset($candidate['workspace'])){
        $name=$candidate['workspace'];if(!is_string($name)||!mb_check_encoding($name,'UTF-8')||trim($name)===''||mb_strlen($name)>190||preg_match('/[\p{Cc}]/u',$name))throw new InvalidArgumentException('Use a literal workspace name.');
        $candidate['workspace']=trim($name);
        if($query!==''&&!str_contains(mb_strtolower($query),mb_strtolower($candidate['workspace'])))throw new InvalidArgumentException('The workspace name must come from the current request.');
    }
    if($view==='totals'&&array_intersect(array_keys($candidate),['period','start_date','end_date','timezone','recording_id','album_id','site_id']))throw new InvalidArgumentException('Retained totals cannot drop date, song, album or site selectors.');
    if(isset($candidate['period'])&&!in_array($candidate['period'],['7d','30d','90d','custom'],true))throw new InvalidArgumentException('Choose a supported period.');
    if(isset($candidate['channel'])&&!in_array($candidate['channel'],$view==='totals'?['all','native','provider']:['all','native','provider','legacy'],true))throw new InvalidArgumentException('Choose a supported listening source.');
    if(isset($candidate['traffic'])&&!in_array($candidate['traffic'],['all','audience','tests'],true))throw new InvalidArgumentException('Choose a supported traffic filter.');
    if(isset($candidate['timezone'])&&(!is_string($candidate['timezone'])||!in_array($candidate['timezone'],DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true)))throw new InvalidArgumentException('Choose a supported reporting timezone.');
    foreach(['recording_id','site_id'] as $field)if(isset($candidate[$field]))music_analytics_v1_uuid($candidate[$field]);
    if(isset($candidate['album_id']))music_analytics_v1_integer($candidate['album_id'],0,2147483647);
    foreach(['start_date','end_date'] as $field)if(isset($candidate[$field]))music_analytics_v1_date($candidate[$field],new DateTimeZone($candidate['timezone']??'UTC'));
    if(array_intersect(array_keys($candidate),['start_date','end_date'])&&($candidate['period']??null)!=='custom')throw new InvalidArgumentException('Explicit dates require a custom period.');
    if(($candidate['period']??null)==='custom'&&(!isset($candidate['start_date'])||!isset($candidate['end_date'])))throw new InvalidArgumentException('Choose both report dates.');
    return array_replace($candidate,['view'=>$view]);
}

/** Permission discovery does not create/select an ambient workspace. */
function vp3_music_performance_workspaces_v1(PDO $pdo,array $user,?string $name=null): array
{
    $owner=(int)($user['id']??0);if($owner<1)return [];
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([$owner]);$live=$q->fetch(PDO::FETCH_ASSOC);if(!$live)return [];
    $admin=function_exists('user_has_role')&&user_has_role('admin',$live);
    $sql='SELECT w.id,w.workspace_name FROM artist_workspaces_v181 w WHERE ';$args=[];
    if($admin)$sql.='1=1';
    else{$sql.="(w.artist_user_id=? OR EXISTS (SELECT 1 FROM artist_team_members t WHERE t.artist_user_id=w.artist_user_id AND t.member_user_id=? AND t.team_role='manager'))";$args=[$owner,$owner];}
    if($name!==null){$sql.=' AND LOWER(w.workspace_name)=LOWER(?)';$args[]=$name;}
    $q=$pdo->prepare($sql.' ORDER BY w.id LIMIT 101');$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)>100)throw new RuntimeException('Name the exact workspace to narrow the report.',422);
    $out=[];foreach($rows as $row){$id=(int)$row['id'];if(!music_analytics_v1_can_view($pdo,$live,$id))continue;
        if($name!==null&&mb_strtolower($name)!==mb_strtolower($row['workspace_name']))continue;
        $out[]=['id'=>$id,'name'=>music_analytics_v1_text($row['workspace_name'])];}
    return $out;
}

function vp3_music_performance_permission_v1(PDO $pdo,array $user): bool
{return vp3_music_performance_ready_v1($pdo)&&vp3_music_performance_workspaces_v1($pdo,$user)!==[];}

function vp3_music_performance_chat_reference_v1(array $performance): array
{return array_intersect_key($performance,array_flip(['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash']));}

function vp3_music_performance_chat_reply_v1(array $performance,?array $proof=null,bool $replayed=false,int $userMessageId=0): array
{
    $label=$performance['view']==='totals'?'all retained measured history':$performance['period']['start_date'].' through '.$performance['period']['end_date'].' ('.$performance['period']['timezone'].')';
    $answer=$performance['workspace']['name'].' — '.$label.".\n";
    $answer.=implode("\n",array_column($performance['observations'],'text'));
    if($performance['recommendation']!==null)$answer.="\nNext: ".$performance['recommendation']['text'];
    $result=['handled'=>true,'music_performance_handled_v1'=>true,'answer'=>$answer,'actions'=>[],'sources'=>[],
        'tool_receipt'=>vp3_tool_receipt_v1('music.performance.read','read','read_complete','',0,count($performance['ranking']['items'])),
        'music_performance_v1'=>$performance,'music_performance_snapshot_v1'=>vp3_music_performance_chat_reference_v1($performance),
        'music_performance_user_message_id'=>$userMessageId,'replayed'=>$replayed];
    if($proof!==null)$result['music_performance_review_v1']=$proof;return $result;
}

function vp3_music_performance_chat_clarify_v1(string $message,array $choices=[]): array
{
    $choices=array_slice($choices,0,10);
    if($choices)$message.=' '.implode('; ',array_map(static fn(array $row):string=>$row['name'].' (workspace '.$row['id'].')',$choices)).'.';
    return ['handled'=>true,'music_performance_handled_v1'=>true,'answer'=>$message,'actions'=>[],'sources'=>[],
        'tool_receipt'=>vp3_tool_receipt_v1('music.performance.read','read','clarification_required')]
        +($choices?['music_performance_choices_v1'=>array_map(static fn(array $row):array=>[
            'id'=>$row['id'],'owner_user_id'=>$row['owner_user_id']],$choices)]:[]);
}

/** Live-only choices are reprojected after later collectors, immediately before output. */
function vp3_music_performance_chat_choices_release_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $tool): string
{
    $references=$tool['music_performance_choices_v1']??null;
    if($references===null)return (string)($tool['answer']??'');
    if(($tool['tool_receipt']['capability']??null)!=='music.performance.read'||($tool['tool_receipt']['status']??null)!=='clarification_required'
        ||!is_array($references)||!array_is_list($references)||!$references||count($references)>10)
        throw new RuntimeException('The current workspace choices could not be verified.',409);
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,$conversationId);$choices=[];$seen=[];
    foreach($references as $reference){
        if(!is_array($reference)||array_keys($reference)!==['id','owner_user_id']||!is_int($reference['id'])||$reference['id']<1
            ||!is_int($reference['owner_user_id'])||$reference['owner_user_id']<1||isset($seen[$reference['id']]))
            throw new RuntimeException('The current workspace choices could not be verified.',409);
        $seen[$reference['id']]=true;
        try{$row=vp3_music_performance_workspace_v1($pdo,$scope,$reference['id']);}
        catch(RuntimeException $error){if($error instanceof PDOException||!in_array((int)$error->getCode(),[403,404],true))throw $error;continue;}
        if((int)$row['artist_user_id']!==$reference['owner_user_id'])continue;
        $choices[]=['id'=>$reference['id'],'owner_user_id'=>$reference['owner_user_id'],'name'=>music_analytics_v1_text($row['workspace_name'])];
    }
    // A later choice lookup must not retain an earlier changed source.
    foreach($choices as $index=>$choice){
        try{$row=vp3_music_performance_workspace_v1($pdo,$scope,$choice['id']);}
        catch(RuntimeException $error){if($error instanceof PDOException||!in_array((int)$error->getCode(),[403,404],true))throw $error;unset($choices[$index]);continue;}
        if((int)$row['artist_user_id']!==$choice['owner_user_id']||music_analytics_v1_text($row['workspace_name'])!==$choice['name'])unset($choices[$index]);
    }
    vp3_music_performance_scope_v1($pdo,$scope['user'],$agentId,$conversationId);
    return vp3_music_performance_chat_clarify_v1($choices?'Which Music Workspace should I report on?':
        'I could not find a currently authorized Music Workspace matching that request. Choose its exact workspace.',array_values($choices))['answer'];
}

/** Clarification names are live choices, not retained report evidence. */
function vp3_music_performance_chat_storage_v1(array $tool,string $answer,array $context): array
{
    if(($tool['tool_receipt']['capability']??null)!=='music.performance.read')return [$answer,$context];
    unset($context['music_performance_choices_v1']);
    $context['music_performance_private_v1']=true;$context['skip_brain_archive']=true;
    foreach(['sources','actions','media','stem_media','cards','agent_context','knowledge','cognitive_turn','sticky_notes'] as $field)$context[$field]=[];
    foreach(['canvas_media','navigation_context','task_context','transcript_context','system_app_plan','system_app_action_card','profile_webmcp_plan','profile_webmcp_return'] as $field)$context[$field]=null;
    $context['playlist_title']='';
    return ['A private Music Workspace report needed a more specific request. Ask again to see current choices.',$context];
}

function vp3_music_performance_chat_execute_v1(PDO $pdo,array $user,array $principal,array $plan,array $context=[]): array
{
    if(is_array($context['music_performance_context_v1']??null))$context=array_replace($context,$context['music_performance_context_v1']);
    $query=$context['query']??'';if(!is_string($query)||trim($query)==='')throw new RuntimeException('Use the current saved request for a performance report.',409);$query=trim($query);
    $agent=(int)($principal['agent_id']??0);$cid=(int)($context['conversation_id']??0);
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agent,$cid);
    if(($principal['kind']??null)!==$scope['principal']['kind']||($agent>0&&(int)($principal['owner_user_id']??0)!==$scope['owner_user_id']))throw new RuntimeException('Use the current owner Agent in a private Chat.',403);
    if(($context['authority']??null) instanceof Closure)($context['authority'])();
    $mid=(int)($context['user_message_id']??0);$requestId=(string)($context['request_id']??'');
    if($requestId===''){
        if($mid<1)throw new RuntimeException('A stable performance request is required.',409);
        $hex=hash('sha256',vp3_music_performance_encode_v1(['legacy-performance',$scope['owner_user_id'],$agent,$cid,$mid,hash('sha256',$query)]));
        $requestId=substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-a'.substr($hex,17,3).'-'.substr($hex,20,12);
    }
    $existing=vp3_music_performance_chat_replay_v1($pdo,$scope['user'],$agent,$requestId,$context['requested_conversation_id']??$cid,$query);
    if($existing!==null)return $existing['tool_result'];
    $plan=vp3_music_performance_plan_v1($plan,$query);
    // A model can choose report semantics, but cannot choose an arbitrary
    // authorized workspace or a private entity identifier the owner did not name.
    if(preg_match('/\bworkspaces?\s*(?:ids?\s*)?[:=#]?\s*[0-9]+\s*(?:[,\x2f&]|\b(?:and|or)\b)\s*[0-9]/iu',$query))
        return vp3_music_performance_chat_clarify_v1('Choose one exact Music Workspace for this report.');
    preg_match_all('/\bworkspaces?\s*(?:ids?\s*)?[:=#]?\s*([+-]?[0-9][\p{L}\p{N}_.+-]*)/iu',$query,$matches);
    $explicitIds=[];
    foreach($matches[1]??[] as $token){
        // A sentence-ending period is punctuation. A decimal, exponent, signed
        // or suffixed token is not a partial integer or an unspecified scope.
        $id=rtrim($token,'.');
        if(!preg_match('/\A[1-9][0-9]{0,9}\z/D',$id)||(float)$id>2147483647)
            return vp3_music_performance_chat_clarify_v1('Use one valid integer Music Workspace identifier for this report.');
        $explicitIds[]=$id;
    }
    $explicitIds=array_values(array_unique($explicitIds));
    if(count($explicitIds)>1)return vp3_music_performance_chat_clarify_v1('Choose one exact Music Workspace for this report.');
    if($explicitIds){
        $explicit=$explicitIds[0];
        if(!preg_match('/\A[1-9][0-9]{0,9}\z/D',$explicit)||(float)$explicit>2147483647)throw new RuntimeException('Use a valid workspace identifier.',422);
        if(isset($plan['workspace_id'])&&$plan['workspace_id']!==(int)$explicit)return vp3_music_performance_chat_clarify_v1('The workspace selector did not match your request. Choose its exact workspace.');
        unset($plan['workspace']);$plan['workspace_id']=(int)$explicit;
    }else unset($plan['workspace_id']);
    foreach(['recording_id'=>'recording','site_id'=>'site'] as $field=>$label)if(($plan[$field]??'')!==''&&!str_contains(mb_strtolower($query),mb_strtolower($plan[$field])))
        return vp3_music_performance_chat_clarify_v1('Choose the exact '.$label.' identifier for this report, or ask for the whole workspace.');
    if(($plan['album_id']??0)>0&&!preg_match('/\balbum\s*(?:id\s*)?[:=#]?\s*'.preg_quote((string)$plan['album_id'],'/').'(?![0-9])/iu',$query))
        return vp3_music_performance_chat_clarify_v1('Choose the exact album identifier for this report, or ask for the whole workspace.');
    if(isset($plan['workspace_id'])){
        vp3_music_performance_workspace_v1($pdo,$scope,$plan['workspace_id']);
        $wid=$plan['workspace_id'];
    }else{
        $choices=[];
        foreach(vp3_music_performance_workspaces_v1($pdo,$scope['user'],$plan['workspace']??null) as $workspace){
            try{$row=vp3_music_performance_workspace_v1($pdo,$scope,$workspace['id']);}
            catch(RuntimeException $error){if($error instanceof PDOException)throw $error;continue;}
            $choices[]=['id'=>$workspace['id'],'owner_user_id'=>(int)$row['artist_user_id'],'name'=>music_analytics_v1_text($row['workspace_name'])];
        }
        if(count($choices)!==1)return vp3_music_performance_chat_clarify_v1(!$choices?'I could not find a currently authorized Music Workspace matching that request. Choose its exact workspace.':'Which Music Workspace should I report on?',$choices);
        $wid=$choices[0]['id'];
    }
    $selectors=array_intersect_key($plan,array_flip(['period','start_date','end_date','timezone','channel','traffic','recording_id','album_id','site_id']));$selectors['workspace_id']=$wid;
    if($plan['view']==='dated'&&!isset($selectors['timezone'])){
        if(!function_exists('agent_scheduling_schema_ready_v430'))require_once __DIR__.'/agent-scheduling-v430.php';
        if(!function_exists('user_calendar_default_timezone_v1300'))require_once __DIR__.'/user-calendar-v1300.php';
        $selectors['timezone']=user_calendar_default_timezone_v1300($pdo,$scope['user']);
    }
    $response=vp3_music_performance_report_v1($pdo,$scope['user'],$agent,$cid,['view'=>$plan['view'],'selectors'=>$selectors],
        ['kind'=>'chat','request_id'=>$requestId,'requested_conversation_id'=>$context['requested_conversation_id']??$cid,
            'chat_user_message_id'=>$mid,'query_hash'=>hash('sha256',$query)]+array_intersect_key($context,['now_ms'=>true]));
    $row=vp3_music_performance_request_row_v1($pdo,$scope['owner_user_id'],vp3_music_performance_request_key_v1($requestId));
    $original=vp3_music_performance_scope_v1($pdo,$scope['user'],$agent,(int)$row['conversation_id']);
    $performance=vp3_music_performance_load_v1($pdo,$original,$row,$row['result_hash'],false);
    return vp3_music_performance_chat_reply_v1($performance,$response['music_performance_review_v1']??null,$response['replayed'],(int)$row['user_message_id']);
}

function vp3_music_performance_chat_project_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $marker,int $expectedMessageId=0): array
{
    vp3_music_performance_fields_v1($marker,['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash']);
    if(($marker['protocol']??null)!==VP3_MUSIC_PERFORMANCE_PROTOCOL_V1||($marker['owner_user_id']??null)!==(int)$user['id']
        ||($marker['agent_id']??null)!==$agentId||($marker['conversation_id']??null)!==$conversationId||!is_array($marker['reference']??null)||!is_string($marker['result_hash']??null))
        throw new RuntimeException('The performance response belongs to another Chat.',409);
    $performance=vp3_music_performance_read_v1($pdo,$user,$agentId,$conversationId,$marker['reference'],$marker['result_hash']);
    if($expectedMessageId>0&&($performance['origin']['message_id']??null)!==$expectedMessageId)throw new RuntimeException('The original report reply changed.',409);
    return vp3_music_performance_chat_reply_v1($performance,null,true);
}

function vp3_music_performance_chat_history_v1(PDO $pdo,array $user,int $agentId,int $conversationId,array $rows): array
{
    foreach($rows as &$row){
        if(($row['role']??null)!=='assistant')continue;$context=json_decode((string)($row['context_json']??''),true);
        if(!is_array($context))continue;
        if(!array_key_exists('music_performance_v1',$context)){
            if(!empty($context['music_performance_private_v1'])||($context['tool_receipt']['capability']??null)==='music.performance.read'){
                [$row['message'],$context]=vp3_music_performance_chat_storage_v1(['tool_receipt'=>['capability'=>'music.performance.read']],(string)$row['message'],$context);
                $row['context_json']=json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            }
            continue;
        }
        $marker=$context['music_performance_v1'];unset($context['music_performance_v1'],$context['music_performance_review_v1']);
        $context['sources']=$context['actions']=$context['media']=[];$context['skip_brain_archive']=true;
        try{
            if(!is_array($marker))throw new RuntimeException('The saved performance marker is invalid.',409);
            $tool=vp3_music_performance_chat_project_v1($pdo,$user,$agentId,$conversationId,$marker,(int)$row['id']);
            $row['message']=$tool['answer'];$context['music_performance_v1']=$tool['music_performance_snapshot_v1'];$context['tool_receipt']=$tool['tool_receipt'];
        }catch(RuntimeException $error){if(!in_array((int)$error->getCode(),[403,404,409,410,422,503],true))throw $error;
            $row['message']='This saved artist performance report is unavailable with current access.';unset($context['tool_receipt']);}
        $row['context_json']=json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }unset($row);return vp3_music_performance_history_guard_v1($pdo,$user,$agentId,$conversationId,$rows);
}

/** Call again after other history collectors; every surviving reply is exact. */
function vp3_music_performance_history_guard_v1(PDO $pdo,array $user,int $agentId,int $cid,array $rows): array
{
    foreach($rows as &$row){
        if(($row['role']??null)!=='assistant')continue;$context=json_decode((string)($row['context_json']??''),true);
        if(!is_array($context)||!array_key_exists('music_performance_v1',$context))continue;
        $marker=$context['music_performance_v1'];unset($context['music_performance_v1'],$context['music_performance_review_v1']);
        $context['sources']=$context['actions']=$context['media']=$context['stem_media']=[];$context['canvas_media']=null;$context['skip_brain_archive']=true;
        try{
            if(!is_array($marker))throw new RuntimeException('The saved performance marker is invalid.',409);
            $tool=vp3_music_performance_chat_project_v1($pdo,$user,$agentId,$cid,$marker,(int)$row['id']);
            $row['message']=$tool['answer'];$context['music_performance_v1']=$tool['music_performance_snapshot_v1'];$context['tool_receipt']=$tool['tool_receipt'];
        }catch(Throwable){$row['message']='This saved artist performance report is unavailable with current access.';unset($context['tool_receipt']);}
        $row['context_json']=json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }unset($row);return $rows;
}

/** A private saved report is not context for an unrelated model turn. */
function vp3_music_performance_model_history_v1(array $rows): array
{
    foreach($rows as &$row){
        if(($row['role']??null)!=='assistant')continue;$context=json_decode((string)($row['context_json']??''),true);
        if(!is_array($context)||(!array_key_exists('music_performance_v1',$context)&&empty($context['music_performance_private_v1'])&&($context['tool_receipt']['capability']??null)!=='music.performance.read'))continue;
        $row['message']='This prior turn concerned a private Music Workspace report.';
        $row['context_json']='{"music_performance_private_v1":true,"skip_brain_archive":true,"sources":[],"actions":[]}';
    }unset($row);return $rows;
}

/** Both normal and recovered persistence insert only under the same canonical lock. */
function vp3_music_performance_chat_bind_reply_v1(PDO $pdo,array $user,array $principal,int $conversationId,array $toolResult,callable $persistAssistant): array
{
    if($pdo->inTransaction())throw new RuntimeException('Bind a report outside an existing transaction.',409);
    $marker=$toolResult['music_performance_snapshot_v1']??null;
    if(!is_array($marker))throw new RuntimeException('An exact performance result is required.',409);
    $agent=(int)($principal['agent_id']??0);$scope=vp3_music_performance_scope_v1($pdo,$user,$agent,$conversationId);
    vp3_music_performance_begin_v1($pdo);
    try{
        $scope=vp3_music_performance_scope_v1($pdo,$user,$agent,$conversationId,true);
        $row=vp3_music_performance_row_v1($pdo,$scope,$marker['reference']??[],true);
        if($row['origin_kind']!=='chat')throw new RuntimeException('Only the original Chat request can bind a reply.',409);
        // The first request can have allocated CID 0 concurrently. The winner's
        // original positive Chat and user message always own the sole reply.
        $original=vp3_music_performance_scope_v1($pdo,$user,$agent,(int)$row['conversation_id'],true);
        $performance=vp3_music_performance_load_v1($pdo,$original,$row,(string)($marker['result_hash']??''),false);
        if(vp3_music_performance_encode_v1($marker)!==vp3_music_performance_encode_v1(vp3_music_performance_chat_reference_v1($performance)))
            throw new RuntimeException('The report reply marker does not match its original request.',409);
        $proof=vp3_music_performance_proof_v1($row);$already=$row['assistant_message_id']!==null;
        if(!$already){
            $tool=vp3_music_performance_chat_reply_v1($performance,$proof,!empty($toolResult['replayed']),(int)$row['user_message_id']);
            $mid=$persistAssistant($tool,vp3_music_performance_chat_reference_v1($performance));
            if(!$pdo->inTransaction())throw new LogicException('The report persistence callback changed its transaction.');
            if(!is_int($mid)||$mid<1)throw new RuntimeException('The report reply could not be saved.',409);
            $row['assistant_message_id']=$mid;
            $q=$pdo->prepare('UPDATE music_performance_snapshots_v1 SET assistant_message_id=? WHERE id=? AND assistant_message_id IS NULL');$q->execute([$mid,$row['id']]);
            if($q->rowCount()!==1)throw new RuntimeException('Another reply already bound this report.',409);
        }
        $performance=vp3_music_performance_load_v1($pdo,$original,$row,$row['result_hash']);
        $tool=vp3_music_performance_chat_reply_v1($performance,$proof,$already||!empty($toolResult['replayed']),(int)$row['user_message_id']);$pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    // Current access is checked again after releasing the write transaction.
    vp3_music_performance_read_v1($pdo,$user,$agent,(int)$row['conversation_id'],['kind'=>'snapshot','id'=>$row['id']],$row['result_hash']);
    return ['state'=>'complete','conversation_id'=>(int)$row['conversation_id'],'user_message_id'=>(int)$row['user_message_id'],
        'assistant_message_id'=>(int)$row['assistant_message_id'],'request_key'=>$row['request_key'],'tool_result'=>$tool];
}

function vp3_music_performance_chat_replay_v1(PDO $pdo,array $user,int $agentId,string $requestId,int $requestedConversationId,string $query,?callable $persistAssistant=null): ?array
{
    if(!vp3_music_performance_ready_v1($pdo))return null;
    $key=vp3_music_performance_request_key_v1($requestId);$owner=(int)($user['id']??0);
    $row=vp3_music_performance_request_row_v1($pdo,$owner,$key);if(!$row)return null;
    if($row['origin_kind']!=='chat'||(int)$row['agent_id']!==$agentId||(int)$row['requested_conversation_id']!==$requestedConversationId
        ||!hash_equals($row['query_hash'],hash('sha256',trim($query))))throw new RuntimeException('This request identifier belongs to another performance turn.',409);
    $scope=vp3_music_performance_scope_v1($pdo,$user,$agentId,(int)$row['conversation_id']);
    $performance=vp3_music_performance_load_v1($pdo,$scope,$row,$row['result_hash'],false);
    $tool=vp3_music_performance_chat_reply_v1($performance,vp3_music_performance_proof_v1($row),true,(int)$row['user_message_id']);
    if($row['assistant_message_id']===null&&$persistAssistant!==null)return vp3_music_performance_chat_bind_reply_v1($pdo,$user,$scope['principal'],(int)$row['conversation_id'],$tool,$persistAssistant);
    return ['state'=>$row['assistant_message_id']===null?'unbound':'complete','conversation_id'=>(int)$row['conversation_id'],'user_message_id'=>(int)$row['user_message_id'],
        'assistant_message_id'=>$row['assistant_message_id']===null?0:(int)$row['assistant_message_id'],'request_key'=>$row['request_key'],'tool_result'=>$tool];
}
