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
    require_once __DIR__.'/agent-specialist-starters-v1.php';
    foreach(VP3_SPECIALIST_STARTERS_V1 as $kind=>$starter){
        $id=$starter['specialist'];
        if(isset(vp3_specialist_catalog_v1()[$id]))$starters[]="WHEN $primary='casual:$kind' THEN '$id'";
    }
    return "CASE WHEN ".$value('opportunity_lane')."='app_suggestions' THEN 'app-suggestions'
        WHEN ".$value('_role_guard_v3.role')." IN ($ids,'ob1') AND length(".$value('_role_guard_v3.digest').")=64 THEN ".$value('_role_guard_v3.role')."
        WHEN $tool='coordination.review' AND ".$value('coordination_route.specialist')."='casual'
            AND $primary LIKE 'casual:starter-%' THEN CASE ".implode(' ',$starters)." ELSE NULL END
        WHEN $stamp IN ($ids) THEN $stamp
        WHEN $tool='connected-sites.scan' AND ".$value('connected_site_target.provider')."='stoneward' THEN 'media'
        WHEN $tool='reminders.read' AND CAST(".$value('office_entry')." AS CHAR) IN ('true','1') THEN 'tasks'
        WHEN ".$value('eyes_visit_ref')." IS NOT NULL THEN 'eyes'
        WHEN $tool='coordination.review' AND ".$value('coordination_route.specialist')."='casual' THEN CASE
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

/** The execution queue has a global claim limit. OB1's inventory is a separate
 * read: a busy role cannot displace another role's open work. Only the current
 * policy's tasks may supply references to the planner. */
function vp3_specialist_open_assignments_v1(PDO $pdo,int $owner,int $agentId,array $binding,int $page=0):array
{
    $id=vp3_specialist_task_sql_id_v1($pdo);
    $value=static function(string $path)use($pdo):string{
        $raw="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$.binding.$path')";
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?$raw:"JSON_UNQUOTE($raw)";
    };
    // Keep the four highest-priority rows stable. Rotate the fifth slot
    // through the remaining backlog without expanding the request.
    $page=max(0,$page);
    $query=$pdo->prepare("SELECT id,goal,status,lease_expires_at,next_attempt_at,capability_key,role_id,open_count FROM (
        SELECT scoped.*, COUNT(*) OVER(PARTITION BY role_id) AS open_count,
            ROW_NUMBER() OVER(PARTITION BY role_id ORDER BY
                CASE status WHEN 'executing' THEN 0 WHEN 'approved' THEN 1 WHEN 'queued' THEN 2 ELSE 3 END,id) AS position_in_role
        FROM (
        SELECT r.id,r.goal,r.status,r.lease_expires_at,r.next_attempt_at,r.capability_key,$id AS role_id
        FROM agent_workflow_runs r WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=?
            AND r.source_kind='agent_initiative' AND r.capability_key='initiative.prepare' AND r.execution_target='cloud'
            AND r.status IN ('queued','approved','executing','paused')
            AND CAST(".$value('conversation_id')." AS CHAR)=? AND ".$value('revision')."=?
        ) scoped WHERE role_id IS NOT NULL
        ) ranked WHERE position_in_role<=4 OR position_in_role=5+($page % CASE WHEN open_count>5 THEN open_count-4 ELSE 1 END)
        ORDER BY role_id,position_in_role");
    $query->execute([$owner,(string)$agentId,(string)$binding['conversation_id'],$binding['revision']]);
    return array_values(array_filter($query->fetchAll(PDO::FETCH_ASSOC),static function(array $run)use($binding):bool{
        $goal=json_decode((string)$run['goal'],true);
        return is_array($goal)&&($goal['binding']??null)===$binding&&is_string($goal['tool']??null);
    }));
}

/** Worker-only aggregate across this Agent's conversations. Unrelated owner activity is never an input. */
function vp3_specialist_task_activity_v1(PDO $pdo,int $owner,int $agentId,array $access=[],?array $binding=null,bool $openOnly=false): array
{
    $native=vp3_specialist_task_native_sql_v1($pdo);$id=$native['id'];
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $value=static function(string $path)use($native,$sqlite):string{
        $config=$native['config'];$sql="JSON_EXTRACT(CASE WHEN JSON_VALID($config) THEN $config ELSE '{}' END,'$.$path')";
        return $sqlite?$sql:"JSON_UNQUOTE($sql)";
    };
    // Evaluate the attribution expression once per run. Expanding this CASE
    // inside one OR per role used to repeat the complete JSON reader 28 times.
    // Keep distinct permissions in separate groups, then check each generation
    // before combining any activity. The population stays owner/Agent scoped.
    $fields=['id','generation','global_generation','account_generation','entitlement_revision'];
    $columns=[];
    if($access)foreach($fields as $field)$columns[]='CAST('.$value('_specialist_management.'.$field).' AS CHAR) AS permit_'.$field;
    $projection=$columns?implode(',',$columns).',':'';
    $groups=$columns?',permit_'.implode(',permit_',$fields):'';
    // The continuous pass reads current work only. Historical ledger volume
    // must not set the cost of every short pass.
    $authorized=$openOnly?"r.status IN ('queued','approved','executing','paused')":'1=1';$params=[];
    if($binding!==null){
        $authorized.=" AND CAST({$native['cid']} AS CHAR)=?
            AND (r.source_kind<>'agent_initiative' OR ".$value('binding.revision')."=?)";
        $params[]=(string)($binding['conversation_id']??0);$params[]=(string)($binding['revision']??'');
    }
    $clock=$sqlite?"datetime('now')":"UTC_TIMESTAMP()";
    $q=$pdo->prepare("SELECT $id AS specialist_id,$projection
        COUNT(DISTINCT CASE WHEN r.status IN ('queued','approved') THEN r.id END) AS waiting_count,
        COUNT(DISTINCT CASE WHEN r.status='executing' AND r.lease_expires_at>$clock THEN r.id END) AS running_count,
        COUNT(DISTINCT CASE WHEN r.status='executing' AND (r.lease_expires_at IS NULL OR r.lease_expires_at<=$clock) THEN r.id END) AS expired_count,
        COUNT(DISTINCT CASE WHEN r.status='paused' THEN r.id END) AS paused_count,
        MAX(CASE WHEN a.started_at IS NOT NULL AND a.status IN ('executing','completed')
            THEN COALESCE(a.completed_at,a.heartbeat_at,a.started_at) END) AS last_work_at,
        MAX(CASE WHEN a.started_at IS NOT NULL THEN COALESCE(a.completed_at,a.heartbeat_at,a.started_at) END) AS last_attempt_at,
        MAX(CASE WHEN r.status IN ('queued','approved','executing','paused') THEN 1 ELSE 0 END) AS pending
        FROM agent_workflow_runs r {$native['join']} LEFT JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
        WHERE ($authorized) AND r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=? AND {$native['scope']}
            AND r.execution_target='cloud' GROUP BY specialist_id$groups");
    $q->execute([...$params,$owner,(string)$agentId]);
    // A filtered-out job must not leave stale activity or an undefined entry for the caller.
    $empty=['last_work_epoch'=>0,'last_attempt_epoch'=>0,'pending'=>false];
    $out=array_fill_keys(array_keys(array_intersect_key($access,vp3_specialist_catalog_v1())),$empty);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        if(!isset(vp3_specialist_catalog_v1()[$row['specialist_id']??'']))continue;
        $role=$row['specialist_id'];
        if($access&&!isset($access[$role]))continue;
        if(!empty($access[$role]['ready'])){
            foreach($fields as $field){
                if($row['permit_'.$field]===null||(string)$row['permit_'.$field]!== (string)$access[$role][$field])continue 2;
            }
        }
        $old=$out[$role]??$empty;
        $out[$role]=['last_work_epoch'=>max($old['last_work_epoch'],vp3_specialist_task_epoch_v1($row['last_work_at'])),
            'last_attempt_epoch'=>max($old['last_attempt_epoch'],vp3_specialist_task_epoch_v1($row['last_attempt_at'])),
            'pending'=>$old['pending']||(int)$row['pending']>0];
        foreach(['waiting','running','paused','expired'] as $kind)
            $out[$role]['workload'][$kind]=(int)($old['workload'][$kind]??0)+(int)$row[$kind.'_count'];
    }
    if($openOnly)return $out;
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
function vp3_specialist_direct_task_steps_v1(PDO $pdo,int $owner,int $agentId,int $cid,int $now,?array &$page=null): array
{
    if(!vp3_specialist_task_usage_ready_v1($pdo))return [];
    $filter=$page!==null?' AND specialist_key=?':'';
    $before=$page!==null&&$page['steps']>0?' HAVING MIN(id)<'.(int)$page['steps']:'';
    $limit=$page===null?5:26;
    $q=$pdo->prepare("SELECT s.*,l.service_status FROM (
        SELECT scoped_analyses.*,ROW_NUMBER() OVER(PARTITION BY specialist_key ORDER BY id DESC) AS task_position
        FROM (
            SELECT specialist_key,MIN(id) AS id,MAX(id) AS last_id,MIN(created_at) AS created_at,MAX(created_at) AS updated_at
            FROM ai_execution_ledger WHERE user_id=? AND CAST(COALESCE(agent_id,0) AS CHAR)=? AND conversation_id=?
                AND COALESCE(run_id,0)=0 AND service_status<>'legacy' $filter
            GROUP BY specialist_key,service_key,COALESCE(NULLIF(service_job_key,''),CAST(id AS CHAR)) $before
        ) scoped_analyses
    ) s JOIN ai_execution_ledger l ON l.id=s.last_id AND l.user_id=?
        WHERE s.task_position<=$limit ORDER BY s.id DESC");
    $out=[];
    $q->execute([$owner,(string)$agentId,$cid,...($page!==null?[$page['role']]:[]),$owner]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if($page!==null&&count($rows)>25){
        array_pop($rows);
        $page['next_steps']=(int)end($rows)['id'];
    }
    foreach($rows as $row){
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
function vp3_specialist_recent_tasks_v1(PDO $pdo,array $user,int $agentId,int $cid,array $verifiedItems,int $now,array &$faults=[],?array $access=null,bool $images=true,?array &$page=null): array
{
    if($cid<1)return [];
    $owner=(int)$user['id'];$native=vp3_specialist_task_native_sql_v1($pdo,$images);
    require_once __DIR__.'/agent-top-of-mind-v1.php';
    $cidSql=$native['cid'];$attribution=$native['id'];
    // Queue timestamps use the database wall clock. Attempts and leases
    // use UTC explicitly. Do not apply the application timezone to either.
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $epoch=static fn(string $field):string=>$sqlite?"STRFTIME('%s',$field)":"UNIX_TIMESTAMP($field)";
    $created=$epoch('r.created_at');$updated=$epoch('r.updated_at');
    $where=$page===null?'':" AND ($attribution)=?".($page['runs']>0?' AND r.id<'.(int)$page['runs']:'');
    $window=$page===null?"ROW_NUMBER() OVER(PARTITION BY $attribution ORDER BY r.created_at DESC,r.id DESC)":'1';
    $order=$page===null?'r.created_at DESC,r.id DESC':'r.id DESC LIMIT 26';
    $params=[$owner,(string)$agentId,(string)$cid,...($page===null?[]:[$page['role']])];
    try{
        $q=$pdo->prepare("SELECT r.*,$created AS task_created,$updated AS task_updated,a.id AS task_action_id,a.status AS task_action_status,a.result_json AS task_result_json,
            a.attempt_count AS task_attempt,a.completed_at AS task_completed_at,
            (SELECT p.result_json FROM agent_workflow_receipts p WHERE p.owner_user_id=r.owner_user_id AND p.run_id=r.id
                AND p.action_id=a.id AND p.attempt_no=a.attempt_count AND p.status=CASE
                    WHEN r.status='failed' THEN 'failed'
                    WHEN r.status='approved' AND a.attempt_count>0 THEN 'retry_scheduled'
                    ELSE 'completed' END AND p.executor='cloud'
                ORDER BY p.id DESC LIMIT 1) AS task_receipt_json
            FROM (
                SELECT r.*,$attribution AS task_specialist_id,
                    $window AS task_position
                FROM agent_workflow_runs r {$native['join']}
                WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=? AND {$native['scope']}
                    AND r.execution_target='cloud' AND CAST($cidSql AS CHAR)=? $where
            ) r LEFT JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
                AND a.sequence_no=1 AND a.execution_target='cloud'
            WHERE r.task_position<=5 AND r.task_specialist_id IS NOT NULL ORDER BY $order");
        $verified=array_column($verifiedItems,null,'run_id');$out=[];$runIds=[];
        $q->execute($params);
    }catch(PDOException $error){
        // An incomplete image upgrade must not remove Planning or Coding history.
        if(!$images||!$native['join'])throw $error;
        vp3_history_fault_v8($faults,'images',$error);
        return vp3_specialist_recent_tasks_v1($pdo,$user,$agentId,$cid,$verifiedItems,$now,$faults,$access,false,$page);
    }
    $rows=$page!==null&&$page['runs']===-1?[]:$q->fetchAll(PDO::FETCH_ASSOC);
    if($page!==null&&count($rows)>25){
        array_pop($rows);
        $page['next_runs']=(int)end($rows)['id'];
    }
    foreach($rows as $run){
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
                $run['task_receipt_json']!==null?['status'=>$run['status']==='completed'?'completed':'unverified','result_json'=>$run['task_receipt_json']]:null,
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
                'created_epoch'=>(int)$run['task_created'],
                'updated_epoch'=>(int)$run['task_updated'],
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
            // Only machine codes on the matching run are authority here.
            // Never export an executor's free text, goal, output or exception.
            if(isset($run['task_action_id'])){
                $task['action_id']=(int)$run['task_action_id'];
                $task['attempt']=max(0,(int)$run['task_attempt']);
            }
            if($state==='interrupted')$task['failure_code']='lease_expired';
            elseif($state==='unverified')$task['failure_code']='receipt_unverified';
            elseif(in_array($run['status'],['failed','paused','approved'],true)&&(!empty($run['last_error_class'])||$run['status']==='failed')){
                $code=$run['last_error_class']??null;
                $task['failure_code']=in_array($code,['model_unavailable','quota_exhausted','route_unavailable',
                    'assessment_sources_changed','assessment_unverified','source_unavailable','lease_expired',
                    'public_search_unavailable','cloud_authorization_denied','provider_authentication',
                    'storage_error','storage_contention','storage_schema','storage_collation','provider_unavailable',
                    'source_changed','access_changed','invalid_data','context_limit','timeout','rate_limited'],true)?$code:'unconfirmed';
            }
            if($run['task_receipt_json']!==null&&$run['task_receipt_json']===$run['task_result_json']&&is_array($result)){
                if(in_array($run['status'],['failed','approved'],true)){
                    $cause=$result['failure_cause']??'';
                    if(in_array($cause,['storage_error','storage_schema','storage_collation','storage_contention','storage_duplicate',
                        'source_changed','source_unavailable','public_search_unavailable','model_unavailable','provider_unavailable',
                        'assessment_unverified','assessment_sources_changed','provider_authentication','rate_limited','timeout'],true))
                        $task['failure_code']=$cause;
                    if(in_array($result['search_failure']??'', ['provider_refused','missing_extension','timeout','transport','rate_limit','http_error','unverified_page'],true))
                        $task['search_failure']=$result['search_failure'];
                    if(in_array($result['failure_phase']??'', ['access','assessment','sources','tool','delivery','receipt','validation','commit','save'],true))
                        $task['failed_step']=$result['failure_phase'];
                    if(function_exists('vp3_specialist_fault_public_v1')&&($fault=vp3_specialist_fault_public_v1($result['storage_diagnostic']??null,true)))
                        $task['storage']=$fault;
                }
                if($page!==null){
                    $task['receipt']=true;
                    if(in_array($result['initiative_delivery']??'', ['posted','private','pending','withheld','skipped','blocked'],true))
                        $task['delivery']=$result['initiative_delivery'];
                }
            }
            if($page!==null){
                $started=vp3_specialist_task_epoch_v1($run['started_at']??null);
                if($started>0)$task['started_epoch']=$started;
                if($started>0&&$task['created_epoch']>0&&$started>=$task['created_epoch'])$task['pickup_seconds']=$started-$task['created_epoch'];
                if($task['created_epoch']>$now+5||$task['updated_epoch']>$now+5||($started>0&&$started<$task['created_epoch']))$task['clock_conflict']=true;
            }
            if($run['status']==='approved'&&($retry=vp3_specialist_task_epoch_v1($run['next_attempt_at']??null))>$now)$task['retry_epoch']=$retry;
            if($state==='working')$task['lease_expires_epoch']=vp3_specialist_task_epoch_v1($run['lease_expires_at']);
            if(is_array($safe)&&is_string($safe['result_url']??null))$task['result_url']=$safe['result_url'];
            $out[$id][]=$task;$runIds[]=$runId;
        }catch(Throwable $error){
            vp3_history_fault_v8($faults,$id,$error);
        }
    }
    $mergeSteps=static function(array $tasks)use($pdo,$user,$owner,$agentId,$cid,$now,&$faults,$access,&$page):array{
        try{
            if($page!==null&&$page['steps']===-1)return $tasks;
            $direct=vp3_specialist_direct_task_steps_v1($pdo,$owner,$agentId,$cid,$now,$page);
        }catch(Throwable $error){
            vp3_history_fault_v8($faults,'direct',$error);
            return $tasks;
        }
        if($page===null&&($access===null||!empty($access['media']['allowed']))){
            require_once __DIR__.'/music-hosting-activity-v1.php';
            foreach(array_slice(music_hosting_media_v1($pdo,$user,$agentId,$cid),0,5) as $event){
                $when=intdiv($event['at'],1000);
                $stage=['active'=>'Streaming from VP3','verified'=>'VP3 verified','uploaded'=>'Uploaded to VP3','connected'=>'Connected to Stoneward','synced'=>'Catalog synced','linked'=>'Matched in VP3'][$event['stage']]??'Catalog update';
                $direct['media'][]=['id'=>'hosting:'.substr(hash('sha256',json_encode($event)),0,20),'run_id'=>0,
                    'title'=>$stage.' · '.$event['title'].(!empty($event['album'])?' · '.$event['album']:''),'state'=>'step_completed','created_epoch'=>$when,'updated_epoch'=>$when,
                    'last_engagement_epoch'=>null,'observed_epoch'=>$now,'phase'=>null];
            }
        }
        foreach($direct as $id=>$steps){
            if($access!==null&&empty($access[$id]['allowed']))continue;
            $all=[...($tasks[$id]??[]),...$steps];
            usort($all,static fn(array $a,array $b):int=>($b['created_epoch']<=>$a['created_epoch'])?:strcmp($b['id'],$a['id']));
            $tasks[$id]=$page===null?array_slice($all,0,5):$all;
        }
        return $tasks;
    };
    if(!$runIds)return $mergeSteps($out);
    $slots=implode(',',array_fill(0,count($runIds),'?'));
    // Scheduler approvals, worker checkpoints, delivered/read receipts and opening this panel are not engagement.
    try{
        $engaged=$epoch('created_at');
        $events=$pdo->prepare("SELECT run_id,MAX($engaged) AS engaged_at FROM agent_workflow_events
            WHERE owner_user_id=? AND run_id IN ($slots) AND actor_kind IN ('owner','user')
                AND event_type IN ('initiative_owner_decision','approved','cancelled','retry_requested','pause_requested','paused','resumed',
                    'rescheduled','priority_changed','coding_requested','image_requested') GROUP BY run_id");
        $events->execute([$owner,...$runIds]);$engagements=[];
        foreach($events->fetchAll(PDO::FETCH_ASSOC) as $event){
            $epoch=(int)$event['engaged_at'];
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
    require_once __DIR__.'/agent-specialist-diagnostics-v1.php';
    $faults['_reasons'][$faults[$source]]=vp3_specialist_fault_v1($error,'history');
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
        $result[$id]=($trace?['failure'=>$faults['_reasons'][$trace]??null]:[])+['state'=>$state,'trace'=>$trace,'verified'=>$trace?null:$now,'rows'=>$list,
            'scope'=>substr(hash('sha256',json_encode([$user['id'],$agent,$chat,$policy['revision']??null,$id,
                !empty($grant['ready'])?vp3_specialist_runtime_stamp_v1($grant):null],JSON_THROW_ON_ERROR)),0,24)];
    }
    return $result;
}
