<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';

/** Fixed native attribution only. Neither titles nor user/model supplied display names select a role. */
function vp3_specialist_task_sql_id_v1(PDO $pdo): string
{
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $value=static function(string $path)use($sqlite):string{
        $sql="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$.$path')";
        return $sqlite?$sql:"JSON_UNQUOTE($sql)";
    };
    $tool=$value('tool');$primary=$value('primary');$stamp=$value('_specialist_management.id');
    $cases=[];
    require_once __DIR__.'/agent-initiative-specialist-registry-v1.php';
    $groups=[];
    foreach(VP3_INITIATIVE_EXECUTORS_V3 as $name=>$id)if($id!=='ob1')$groups[$id][]=$name;
    foreach($groups as $id=>$tools)$cases[]="WHEN $tool IN ('".implode("','",$tools)."') THEN '$id'";
    $ids="'".implode("','",array_keys(vp3_specialist_catalog_v1()))."'";
    $starters=[];
    foreach(vp3_specialist_catalog_v1() as $id=>$row)$starters[]="WHEN $primary='casual:starter-$id' THEN '$id'";
    return "CASE WHEN ".$value('opportunity_lane')."='app_suggestions' THEN 'app-suggestions'
        WHEN ".$value('_role_guard_v3.role')." IN ($ids,'ob1') AND length(".$value('_role_guard_v3.digest').")=64 THEN ".$value('_role_guard_v3.role')."
        WHEN $stamp IN ($ids) THEN $stamp
        WHEN $tool='connected-sites.scan' AND ".$value('connected_site_target.provider')."='stoneward' THEN 'media'
        WHEN $tool='reminders.read' AND CAST(".$value('office_entry')." AS CHAR) IN ('true','1') THEN 'tasks'
        WHEN ".$value('eyes_visit_ref')." IS NOT NULL THEN 'eyes'
        WHEN $tool='coordination.review' AND ".$value('coordination_route.specialist')."='casual' THEN CASE
            ".implode(' ',$starters)."
            WHEN $primary IN ('casual:music','casual:youtube','casual:youtube_history','casual:media') THEN 'media'
            WHEN $primary='casual:email' THEN 'gmail' WHEN $primary='casual:today' THEN 'planning'
            WHEN $primary='casual:resume' THEN 'tasks' ELSE 'ob1' END
        WHEN $tool='coordination.review' AND ".$value('coordination_work.specialist')." IN ($ids) THEN ".$value('coordination_work.specialist')."
        WHEN $tool='coordination.review' AND ".$value('coordination_route.specialist')." IN ($ids) THEN ".$value('coordination_route.specialist')."
        WHEN r.capability_key='initiative.plan' THEN 'ob1'
        ".implode(' ',$cases)."
        WHEN $tool IN ('work.prepare_private','chat.check_in') AND ($primary LIKE 'task:%' OR $primary LIKE 'task-list:%') THEN 'tasks'
        WHEN $tool IN ('work.prepare_private','chat.check_in') AND ($primary LIKE 'calendar:event:%' OR $primary LIKE 'reminder:%') THEN 'planning'
        ELSE NULL END";
}

function vp3_specialist_task_epoch_v1(mixed $value): int
{
    if(!is_string($value)||!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',$value))return 0;
    $time=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('UTC'));
    $errors=DateTimeImmutable::getLastErrors();
    return $time&&($errors===false||!$errors['warning_count']&&!$errors['error_count'])?$time->getTimestamp():0;
}

/** Include the existing Coding and Image queues without hydrating prompts, source files or assets. */
function vp3_specialist_task_native_sql_v1(PDO $pdo,bool $images=true): array
{
    $id=vp3_specialist_task_sql_id_v1($pdo);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $value=static function(string $json,string $path)use($sqlite):string{
        $sql="JSON_EXTRACT(CASE WHEN JSON_VALID($json) THEN $json ELSE '{}' END,'$.$path')";
        return $sqlite?$sql:"JSON_UNQUOTE($sql)";
    };
    $cid='COALESCE('.$value('r.goal','binding.conversation_id').','.$value('r.goal','conversation_id').')';
    $join='';$config='r.goal';$scope="((r.source_kind='agent_initiative' AND r.capability_key IN ('initiative.plan','initiative.prepare'))
        OR (r.source_kind='coding_canvas' AND r.capability_key IN ('coding.build','coding.repair')))";
    if($images&&table_exists('agent_image_generations_v1')){
        // Generation IDs are opaque, case-sensitive bytes. The image table
        // inherits the host default, which can differ from the workflow table.
        $generation=$sqlite?'g.generation_id=r.source_key':'CAST(g.generation_id AS BINARY)=CAST(r.source_key AS BINARY)';
        $join="LEFT JOIN agent_image_generations_v1 g ON r.source_kind='image_generation' AND g.run_id=r.id
            AND g.owner_user_id=r.owner_user_id AND g.agent_id=COALESCE(r.agent_id,0) AND $generation";
        $mode=$value('g.config_json','mode');
        $id="CASE WHEN r.source_kind='image_generation' AND g.run_id IS NOT NULL THEN CASE
            WHEN $mode IN ('workspace','profile_owner_reference','canvas_app','canvas_icon') THEN NULL
            WHEN $mode IN ('marketing_scene','marketing_reference') THEN 'marketing' ELSE 'image-generator' END ELSE $id END";
        $cid="COALESCE($cid,g.conversation_id)";
        $config="CASE WHEN r.source_kind='image_generation' THEN g.config_json ELSE r.goal END";
        $scope="($scope OR (r.source_kind='image_generation' AND r.capability_key='images.generate' AND g.run_id IS NOT NULL AND r.origin='chat'))";
    }
    return ['id'=>$id,'cid'=>$cid,'join'=>$join,'scope'=>$scope,'config'=>$config];
}

/** Worker-only aggregate across this Agent's conversations. Unrelated owner activity is never an input. */
function vp3_specialist_task_activity_v1(PDO $pdo,int $owner,int $agentId,array $access=[],?array $binding=null): array
{
    $native=vp3_specialist_task_native_sql_v1($pdo);$id=$native['id'];
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $value=static function(string $path)use($native,$sqlite):string{
        $config=$native['config'];$sql="JSON_EXTRACT(CASE WHEN JSON_VALID($config) THEN $config ELSE '{}' END,'$.$path')";
        return $sqlite?$sql:"JSON_UNQUOTE($sql)";
    };
    $fences=[];$params=[];
    foreach($access as $key=>$state){
        if(!isset(vp3_specialist_catalog_v1()[$key]))continue;
        $clause="($id=?)";$params[]=$key;
        if(($state['ready']??false)===true){
            $tests=[];
            foreach(['id','generation','global_generation','account_generation','entitlement_revision'] as $field){
                $tests[]='CAST('.$value('_specialist_management.'.$field).' AS CHAR)=?';$params[]=(string)$state[$field];
            }
            $clause='('.$clause.' AND '.implode(' AND ',$tests).')';
        }
        $fences[]=$clause;
    }
    $authorized=$access?'('.($fences?implode(' OR ',$fences):'0=1').')':'1=1';
    if($binding!==null){
        $authorized.=" AND CAST({$native['cid']} AS CHAR)=?
            AND (r.source_kind<>'agent_initiative' OR ".$value('binding.revision')."=?)";
        $params[]=(string)($binding['conversation_id']??0);$params[]=(string)($binding['revision']??'');
    }
    $q=$pdo->prepare("SELECT $id AS specialist_id,
        MAX(CASE WHEN a.started_at IS NOT NULL AND a.status IN ('executing','completed')
            THEN COALESCE(a.completed_at,a.heartbeat_at,a.started_at) END) AS last_work_at,
        MAX(CASE WHEN a.started_at IS NOT NULL THEN COALESCE(a.completed_at,a.heartbeat_at,a.started_at) END) AS last_attempt_at,
        MAX(CASE WHEN r.status IN ('queued','approved','executing','paused') THEN 1 ELSE 0 END) AS pending
        FROM agent_workflow_runs r {$native['join']} LEFT JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
        WHERE ($authorized) AND r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=? AND {$native['scope']}
            AND r.execution_target='cloud' GROUP BY specialist_id");
    $q->execute([...$params,$owner,(string)$agentId]);
    // A filtered-out job must not leave stale activity or an undefined entry for the caller.
    $empty=['last_work_epoch'=>0,'last_attempt_epoch'=>0,'pending'=>false];
    $out=array_fill_keys(array_keys(array_intersect_key($access,vp3_specialist_catalog_v1())),$empty);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        if(!isset(vp3_specialist_catalog_v1()[$row['specialist_id']??'']))continue;
        $out[$row['specialist_id']]=['last_work_epoch'=>vp3_specialist_task_epoch_v1($row['last_work_at']),
            'last_attempt_epoch'=>vp3_specialist_task_epoch_v1($row['last_attempt_at']),'pending'=>(int)$row['pending']>0];
    }
    if(vp3_specialist_task_usage_ready_v1($pdo)){
        $conversation=$binding===null?'':' AND conversation_id=?';
        $ledgerParams=[$owner,(string)$agentId];
        if($binding!==null)$ledgerParams[]=(int)($binding['conversation_id']??0);
        $q=$pdo->prepare("SELECT specialist_key,MAX(CASE WHEN service_status='completed' THEN created_at END) AS worked_at,
            MAX(created_at) AS attempted_at FROM ai_execution_ledger
            WHERE user_id=? AND CAST(COALESCE(agent_id,0) AS CHAR)=?
                AND service_status IN ('completed','failed','unknown','rejected') $conversation GROUP BY specialist_key");
        $q->execute($ledgerParams);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $id=$row['specialist_key'];if(!isset(vp3_specialist_catalog_v1()[$id]))continue;
            if($access&&!isset($access[$id]))continue;
            $out[$id]??=$empty;
            $out[$id]['last_attempt_epoch']=max($out[$id]['last_attempt_epoch'],vp3_specialist_task_epoch_v1($row['attempted_at']));
            $out[$id]['last_work_epoch']=max($out[$id]['last_work_epoch'],vp3_specialist_task_epoch_v1($row['worked_at']));
        }
    }
    return $out;
}

function vp3_specialist_task_usage_ready_v1(PDO $pdo): bool
{
    if(!table_exists('ai_execution_ledger'))return false;
    try{return $pdo->query('SELECT id,user_id,agent_id,conversation_id,run_id,specialist_key,service_key,service_job_key,service_status,created_at
        FROM ai_execution_ledger WHERE 1=0')!==false;}
    catch(PDOException $error){return false;} // Optional additive ledger fields need Database Upgrade.
}

/** Direct specialist analyses use their canonical usage receipts. Admission is not completion or a live lease.
 * Group retries of one service job and omit calls already represented by a native workflow. */
function vp3_specialist_direct_task_steps_v1(PDO $pdo,int $owner,int $agentId,int $cid,int $now): array
{
    if(!vp3_specialist_task_usage_ready_v1($pdo))return [];
    $q=$pdo->prepare("SELECT s.*,l.service_status FROM (
        SELECT scoped_analyses.*,ROW_NUMBER() OVER(PARTITION BY specialist_key ORDER BY created_at DESC,id DESC) AS task_position
        FROM (
            SELECT specialist_key,MIN(id) AS id,MAX(id) AS last_id,MIN(created_at) AS created_at,MAX(created_at) AS updated_at
            FROM ai_execution_ledger WHERE user_id=? AND CAST(COALESCE(agent_id,0) AS CHAR)=? AND conversation_id=?
                AND COALESCE(run_id,0)=0 AND service_status<>'legacy'
            GROUP BY specialist_key,service_key,COALESCE(NULLIF(service_job_key,''),CAST(id AS CHAR))
        ) scoped_analyses
    ) s JOIN ai_execution_ledger l ON l.id=s.last_id AND l.user_id=?
        WHERE s.task_position<=5 ORDER BY s.created_at DESC,s.id DESC");
    $out=[];
    $q->execute([$owner,(string)$agentId,$cid,$owner]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $id=$row['specialist_key'];$definition=vp3_specialist_catalog_v1()[$id]??null;
            if($definition===null)continue;
            $status=$row['service_status'];
            $out[$id][]=['id'=>'execution:'.(int)$row['id'],'run_id'=>0,'title'=>$definition['label'].' analysis',
                'state'=>match($status){'completed'=>'step_completed','failed','rejected'=>'failed',default=>'unverified'},
                'created_epoch'=>vp3_specialist_task_epoch_v1($row['created_at']),
                'updated_epoch'=>vp3_specialist_task_epoch_v1($row['updated_at']),
                'last_engagement_epoch'=>null,'observed_epoch'=>$now,'phase'=>null];
    }
    return $out;
}

/** Latest five canonical assignments per role, scoped to the exact private conversation.
 * Detailed titles/links come only from the existing source-verified feed. Old tasks retain safe kind/status metadata. */
function vp3_specialist_recent_tasks_v1(PDO $pdo,array $user,int $agentId,int $cid,array $verifiedItems,int $now,array &$faults=[],?array $access=null,bool $images=true): array
{
    if($cid<1)return [];
    $owner=(int)$user['id'];$native=vp3_specialist_task_native_sql_v1($pdo,$images);
    require_once __DIR__.'/agent-top-of-mind-v1.php';
    $cidSql=$native['cid'];$attribution=$native['id'];
    try{
        $q=$pdo->prepare("SELECT r.*,a.id AS task_action_id,a.status AS task_action_status,a.result_json AS task_result_json,
            a.attempt_count AS task_attempt,a.completed_at AS task_completed_at,
            (SELECT p.result_json FROM agent_workflow_receipts p WHERE p.owner_user_id=r.owner_user_id AND p.run_id=r.id
                AND p.action_id=a.id AND p.attempt_no=a.attempt_count AND p.status='completed' AND p.executor='cloud'
                ORDER BY p.id DESC LIMIT 1) AS task_receipt_json
            FROM (
                SELECT r.*,$attribution AS task_specialist_id,
                    ROW_NUMBER() OVER(PARTITION BY $attribution ORDER BY r.created_at DESC,r.id DESC) AS task_position
                FROM agent_workflow_runs r {$native['join']}
                WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=? AND {$native['scope']}
                    AND r.execution_target='cloud' AND CAST($cidSql AS CHAR)=?
            ) r LEFT JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
                AND a.sequence_no=1 AND a.execution_target='cloud'
            WHERE r.task_position<=5 AND r.task_specialist_id IS NOT NULL ORDER BY r.created_at DESC,r.id DESC");
        $verified=array_column($verifiedItems,null,'run_id');$out=[];$runIds=[];
        $q->execute([$owner,(string)$agentId,(string)$cid]);
    }catch(PDOException $error){
        // An incomplete image upgrade must not remove Planning or Coding history.
        if(!$images||!$native['join'])throw $error;
        vp3_history_fault_v8($faults,'images',$error);
        return vp3_specialist_recent_tasks_v1($pdo,$user,$agentId,$cid,$verifiedItems,$now,$faults,$access,false);
    }
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $run){
        $id=$run['task_specialist_id'];
        if($id!=='ob1'&&(!isset(vp3_specialist_catalog_v1()[$id])||($access!==null&&empty($access[$id]['allowed']))))continue;
        try{
            $goal=json_decode((string)$run['goal'],true);
            if($run['source_kind']==='agent_initiative'){
                if(!is_array($goal)||($goal['binding']['conversation_id']??null)!==$cid)throw new UnexpectedValueException('Invalid task binding');
                if($access!==null&&!empty($access[$id]['ready'])&&isset($goal['_specialist_management'])
                    &&$goal['_specialist_management']!==vp3_specialist_runtime_stamp_v1($access[$id]))continue;
            }
            if(!empty($run['created_at'])&&!vp3_specialist_task_epoch_v1($run['created_at']))throw new UnexpectedValueException('Invalid task time');
            if(!is_array($goal))$goal=[];
            $result=json_decode((string)($run['task_result_json']??''),true);
            $state=vp3_top_of_mind_state_v1($run,['id'=>(int)($run['task_action_id']??0),
                'status'=>$run['task_action_status'],'result_json'=>$run['task_result_json']],
                $run['task_receipt_json']!==null?['status'=>'completed','result_json'=>$run['task_receipt_json']]:null,
                is_array($result)?$result:[],$now);
            if($run['source_kind']!=='agent_initiative'&&$run['status']==='completed'){
                $state=$run['task_action_status']==='completed'&&$run['task_result_json']!==null
                    &&$run['task_result_json']===$run['task_receipt_json']?'completed':'unverified';
            }
            $runId=(int)$run['id'];$safe=$verified[$runId]??null;
            $title=$safe['objective']??match($run['source_kind']){
                'coding_canvas'=>'Build or revise a Canvas app','image_generation'=>'Generate an image',
                default=>match($goal['tool']??''){
                'artist.research','topic.research'=>'Research a selected topic','gmail.prepare_reply'=>'Prepare an email reply',
                'calendar.read','reminders.read'=>'Review planning information','tasks.read','tasks.lists.read'=>'Review tasks and lists',
                'canvas.prepare'=>'Prepare a Canvas app','image.prepare'=>'Prepare an image concept',
                'brainstorm.explore'=>'Explore specialist findings','curiosity.analyze'=>'Analyze a useful question',
                'playlist.prepare'=>'Prepare a playlist','youtube.playback_offer'=>'Prepare a video suggestion',
                'coordination.review'=>'Review a specialist finding',default=>$id==='ob1'?'Review specialist priorities':'Prepare a private next step',
                },
            };
            $task=['id'=>'workflow:'.$runId,'run_id'=>$runId,'title'=>$title,'state'=>$state,
                'created_epoch'=>vp3_specialist_task_epoch_v1($run['created_at']),
                'updated_epoch'=>vp3_specialist_task_epoch_v1($run['updated_at']),
                'last_engagement_epoch'=>null,'observed_epoch'=>$now,
                'phase'=>$state==='working'?match($run['source_kind']){
                    'coding_canvas'=>'coding','image_generation'=>'generating',default=>vp3_initiative_runtime_job_phase_v1($run),
                }:null];
            if($run['source_kind']==='agent_initiative'){
                // A historical stamp identifies who accepted the work even if today's routing differs.
                $task['assignment_reason']=match(true){
                    !isset($goal['_role_guard_v3'])&&isset($goal['_specialist_management']['id'])
                        &&vp3_initiative_goal_specialist_v1($goal)!==$id=>'historical',
                    $id==='tasks'&&($goal['tool']??'')==='reminders.read'=>'office_reminder',
                    $id==='media'&&($goal['tool']??'')==='connected-sites.scan'=>'stoneward',
                    $id==='app-suggestions'&&($goal['opportunity_lane']??'')==='app_suggestions'=>'app_proposal',
                    default=>'executor',
                };
            }
            if($state==='working')$task['lease_expires_epoch']=vp3_specialist_task_epoch_v1($run['lease_expires_at']);
            if(is_array($safe)&&is_string($safe['result_url']??null))$task['result_url']=$safe['result_url'];
            $out[$id][]=$task;$runIds[]=$runId;
        }catch(Throwable $error){
            vp3_history_fault_v8($faults,$id,$error);
        }
    }
    $mergeSteps=static function(array $tasks)use($pdo,$owner,$agentId,$cid,$now,&$faults,$access):array{
        try{
            $direct=vp3_specialist_direct_task_steps_v1($pdo,$owner,$agentId,$cid,$now);
        }catch(Throwable $error){
            vp3_history_fault_v8($faults,'direct',$error);
            return $tasks;
        }
        foreach($direct as $id=>$steps){
            if($access!==null&&empty($access[$id]['allowed']))continue;
            $all=[...($tasks[$id]??[]),...$steps];
            usort($all,static fn(array $a,array $b):int=>($b['created_epoch']<=>$a['created_epoch'])?:strcmp($b['id'],$a['id']));
            $tasks[$id]=array_slice($all,0,5);
        }
        return $tasks;
    };
    if(!$runIds)return $mergeSteps($out);
    $slots=implode(',',array_fill(0,count($runIds),'?'));
    // Scheduler approvals, worker checkpoints, delivered/read receipts and opening this panel are not engagement.
    try{
        $events=$pdo->prepare("SELECT run_id,MAX(created_at) AS engaged_at FROM agent_workflow_events
            WHERE owner_user_id=? AND run_id IN ($slots) AND actor_kind IN ('owner','user')
                AND event_type IN ('initiative_owner_decision','approved','cancelled','retry_requested','pause_requested','paused','resumed',
                    'rescheduled','priority_changed','coding_requested','image_requested') GROUP BY run_id");
        $events->execute([$owner,...$runIds]);$engagements=[];
        foreach($events->fetchAll(PDO::FETCH_ASSOC) as $event){
            $epoch=vp3_specialist_task_epoch_v1($event['engaged_at']);
            if($epoch>0&&$epoch<=$now)$engagements[(int)$event['run_id']]=$epoch;
        }
    }catch(Throwable $error){
        vp3_history_fault_v8($faults,'engagement',$error);
        return $mergeSteps($out);
    }
    foreach($out as &$tasks)foreach($tasks as &$task){
        $epoch=$engagements[$task['run_id']]??null;
        if($epoch!==null&&$epoch>=$task['created_epoch'])$task['last_engagement_epoch']=$epoch;
    }
    unset($tasks,$task);
    return $mergeSteps($out);
}

/** Keep a safe correlation code in the UI. The underlying fault location stays on the server. */
function vp3_history_fault_v8(array &$faults,string $source,Throwable $error):void
{
    if(in_array($error->getCode(),[401,403,404,409,422],true))throw $error;
    $faults[$source]=substr(hash('sha256',implode('|',[$source,get_class($error),$error->getCode(),
        basename($error->getFile()),$error->getLine()])),0,12);
    if(method_exists('Vp3CloudProcessV1','faultLocation'))Vp3CloudProcessV1::faultLocation('history_'.$source,$error);
}

/** Read each shared store once. A single unreadable role or enrichment leaves verified siblings intact. */
function vp3_history_view_v8(PDO $db,array $user,int $agent,int $chat,array $policy,array $access,
    array $verified,int $now,array &$issues):array
{
    $faults=[];$result=[];
    try{$tasks=vp3_specialist_recent_tasks_v1($db,$user,$agent,$chat,$verified,$now,$faults,$access);}
    catch(Throwable $error){
        vp3_history_fault_v8($faults,'storage',$error);
        $tasks=[];
    }
    if($faults)$issues['task_history']=isset($faults['storage'])?'unavailable':'partial';
    foreach(['ob1'=>[]]+$access as $id=>$grant){
        if($id!=='ob1'&&empty($grant['allowed']))continue;
        $trace=$faults['storage']??$faults[$id]??($id!=='ob1'?($faults['direct']??null):null)
            ??(in_array($id,['image-generator','marketing'],true)?($faults['images']??null):null)
            ??(!empty($tasks[$id])?($faults['engagement']??null):null);
        $list=$tasks[$id]??[];
        $state=$trace?($list?'partial':'unavailable'):($list?'ready':'empty');
        $result[$id]=['state'=>$state,'trace'=>$trace,'verified'=>$trace?null:$now,'rows'=>$list,
            'scope'=>substr(hash('sha256',json_encode([$user['id'],$agent,$chat,$policy['revision']??null,$id,
                !empty($grant['ready'])?vp3_specialist_runtime_stamp_v1($grant):null],JSON_THROW_ON_ERROR)),0,24)];
    }
    return $result;
}
