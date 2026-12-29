<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-specialist-registry-v1.php';
require_once __DIR__.'/agent-initiative-runtime-v1.php';
require_once __DIR__.'/agent-ob1-scheduling-v9.php';

/** Canonical child work only; the executive view owns no queue or copied report. */
function vp3_ob1_executive_rows_v1(PDO $pdo,array $user,array $binding,?int $assessment=null,?array $runIds=null): array
{
    if(!agent_job_engine_schema_ready_v1900($pdo))return [];
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $json=static function(string $path)use($sqlite):string{
        $value="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$path')";
        return $sqlite?$value:"JSON_UNQUOTE($value)";
    };
    $parent=$json('$.ob1_assessment_run_id');
    $filter=$assessment===null?"$parent IS NOT NULL AND r.status IN ('completed','failed')":"CAST($parent AS CHAR)=?";
    if($assessment===null)$filter.=' AND a.completed_at<=?';
    if($runIds!==null){
        if(!$runIds||count($runIds)>8||array_filter($runIds,static fn(mixed $id):bool=>!is_int($id)||$id<1))return [];
        $filter.=' AND r.id IN ('.implode(',',array_fill(0,count($runIds),'?')).')';
    }
    $q=$pdo->prepare("SELECT r.id,r.goal,r.status,r.current_action_id,r.lease_expires_at,r.next_attempt_at,
        supervisor.goal AS supervisor_goal,
        a.id AS action_id,a.status AS action_status,a.attempt_count,a.completed_at,a.result_json,a.error_class,
        p.status AS receipt_status,p.result_json AS receipt_json,p.error_class AS receipt_error
        FROM agent_workflow_runs r
        JOIN agent_workflow_runs supervisor ON CAST(supervisor.id AS CHAR)=CAST($parent AS CHAR)
            AND supervisor.owner_user_id=r.owner_user_id AND COALESCE(supervisor.agent_id,0)=COALESCE(r.agent_id,0)
            AND supervisor.source_kind='agent_initiative' AND supervisor.capability_key='initiative.plan'
            AND supervisor.workflow_type='initiative' AND supervisor.execution_target='cloud' AND supervisor.status='completed'
        LEFT JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
            AND a.sequence_no=1 AND a.action_key='initiative.prepare' AND a.capability_key='initiative.prepare'
            AND a.execution_target='cloud'
        LEFT JOIN agent_workflow_receipts p ON p.id=(SELECT MAX(prior.id) FROM agent_workflow_receipts prior
            WHERE prior.run_id=r.id AND prior.action_id=a.id AND prior.owner_user_id=r.owner_user_id
                AND prior.attempt_no=a.attempt_count AND prior.executor='cloud')
        WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=?
            AND r.source_kind='agent_initiative' AND r.workflow_type='initiative'
            AND r.capability_key='initiative.prepare' AND r.execution_target='cloud'
            AND CAST(".$json('$.binding.conversation_id')." AS CHAR)=? AND ".$json('$.binding.revision')."=?
            AND $filter ORDER BY r.id DESC LIMIT 25");
    $params=[(int)$user['id'],(string)vp3_initiative_binding_agent_v1($binding),
        (string)$binding['conversation_id'],$binding['revision']];
    if($assessment!==null)$params[]=(string)$assessment;
    else $params[]=gmdate('Y-m-d H:i:s',time()-30);
    if($runIds!==null)$params=array_merge($params,$runIds);
    $q->execute($params);
    return array_values(array_filter($q->fetchAll(PDO::FETCH_ASSOC),static function(array $row)use($binding,$assessment):bool{
        $goal=json_decode((string)$row['goal'],true);
        $supervisor=json_decode((string)$row['supervisor_goal'],true);
        $parent=$goal['ob1_assessment_run_id']??null;
        return ($goal['binding']??null)===$binding&&($supervisor['binding']??null)===$binding
            &&!isset($supervisor['opportunity_lane'])&&is_int($parent)&&$parent>0&&$parent<(int)$row['id']
            &&($assessment===null||$parent===$assessment);
    }));
}

/** A receipt proves preparation; it does not prove the owner's objective was achieved. */
function vp3_ob1_executive_state_v1(array $row,int $now): string
{
    $status=$row['status'];$action=$row['action_status'];
    if(in_array($status,['completed','failed'],true)){
        $at=agent_job_utc_timestamp_v1900($row['completed_at']);
        if($action!==$status||$row['receipt_status']!==$status||$row['receipt_error']!==$row['error_class']
            ||!is_string($row['result_json'])||$row['result_json']!==$row['receipt_json']||$at<1||$at>$now)return 'unverified';
        $result=json_decode($row['result_json'],true);
        if(!is_array($result))return 'unverified';
        if($status==='failed')return 'failed';
        $work=$result['initiative_tool_result']??null;
        return ($result['effect_state']??null)==='private_draft_ready'&&is_array($work)
            &&is_string($result['initiative_draft']??null)&&($work['draft']??null)===$result['initiative_draft']
            &&agent_workflow_initiative_result_v1400($work)!==[]?'prepared':'unverified';
    }
    if($status==='executing')return $action==='executing'&&(int)$row['current_action_id']===(int)$row['action_id']
        &&agent_job_utc_timestamp_v1900($row['lease_expires_at'])>$now?'working':'unverified';
    if(in_array($status,['approved','queued'],true)&&$action==='queued')return 'queued';
    return match($status){'paused','approval_pending'=>'waiting_owner','cancelled'=>'cancelled',default=>'unverified'};
}

/** Stable terminal work revision: heartbeat, delivery and assessment rows cannot wake themselves. */
function vp3_ob1_executive_revision_v1(PDO $pdo,array $user,array $binding): string
{
    $rows=[];
    foreach(vp3_ob1_executive_rows_v1($pdo,$user,$binding) as $row){
        $state=vp3_ob1_executive_state_v1($row,time());
        $result=$state==='unverified'?[]:json_decode((string)$row['result_json'],true);
        $rows[]=[(int)$row['id'],$state,$result['effect_state']??null,$result['initiative_tool_result']??null,
            $row['error_class'],$result['failure_phase']??null,$result['failure_cause']??null];
    }
    return $rows?hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR)):'';
}

/** Detect work in the exact owner, Agent, Chat and policy scope. */
function vp3_ob1_assessment_pending_v1(PDO $pdo,array $user,array $binding,bool $executingOnly=false,bool $routineOnly=false,?array &$goals=null): bool
{
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $value=static function(string $path)use($sqlite):string{
        $sql="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$path')";
        return $sqlite?$sql:"JSON_UNQUOTE($sql)";
    };
    if($goals!==null)$goals=[];
    // An expired or orphaned execution must not suppress every subsequent
    // review. Lease recovery remains the responsibility of the job engine.
    $pending="(r.status='executing' AND r.lease_expires_at>=UTC_TIMESTAMP()
        AND COALESCE(r.lease_owner,'')<>'' AND COALESCE(r.lease_token,'')<>''
        AND EXISTS (SELECT 1 FROM agent_workflow_actions a WHERE a.id=r.current_action_id
            AND a.run_id=r.id AND a.owner_user_id=r.owner_user_id AND a.status='executing'
            AND a.execution_target='cloud' AND a.capability_key='initiative.plan'))";
    if(!$executingOnly){
        require_once __DIR__.'/agent-coordination-schedule-v1.php';
        $ready=vp3_initiative_job_due_sql_v1($pdo,dispatch:true,retryLookahead:$routineOnly?300:0);
        if($routineOnly){
            $ready.=" AND EXISTS (SELECT 1 FROM agent_workflow_actions a WHERE a.run_id=r.id
                AND a.owner_user_id=r.owner_user_id AND a.sequence_no=1 AND a.status='queued'
                AND a.capability_key='initiative.plan' AND a.execution_target='cloud')";
            // A disconnected assessment has no verified answer. Preserve
            // its own backoff while letting new evidence obtain a fresh review.
            if(column_exists('agent_workflow_runs','last_error_class'))
                $ready.=" AND (COALESCE(r.last_error_class,'')<>'lease_expired' OR r.next_attempt_at IS NULL OR r.next_attempt_at<=UTC_TIMESTAMP())";
            if(column_exists('agent_workflow_runs','approval_status'))$ready.=" AND r.approval_status IN ('approved','not_required')";
        }
        $pending.=" OR (r.status='approved' AND COALESCE(r.lease_owner,'')='' AND $ready)";
    }
    $routine=$routineOnly?" AND ".$value('$.selected_assessment_v1')." IS NULL":'';
    if($routineOnly&&$goals===null)$routine.=" AND ".$value('$.report_only')." IS NULL";
    $q=$pdo->prepare("SELECT r.id,r.status,r.goal FROM agent_workflow_runs r WHERE r.owner_user_id=?
        AND CAST(COALESCE(r.agent_id,0) AS CHAR)=? AND r.source_kind='agent_initiative'
        AND r.workflow_type='initiative'
        AND r.capability_key='initiative.plan' AND r.execution_target='cloud'
        AND ($pending) $routine AND ".$value('$.opportunity_lane')." IS NULL
        AND CAST(".$value('$.binding.conversation_id')." AS CHAR)=? AND ".$value('$.binding.revision')."=?
        ORDER BY r.id DESC LIMIT 25");
    $q->execute([(int)$user['id'],(string)vp3_initiative_binding_agent_v1($binding),
        (string)$binding['conversation_id'],$binding['revision']]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if($routineOnly)$rows=vp3_initiative_dispatch_budget_v1($pdo,$user,$rows);
    foreach($rows as $row){
        $goal=json_decode((string)$row['goal'],true);
        if(($goal['binding']??null)!==$binding)continue;
        if($routineOnly&&isset($goal['_role_guard_v3'])&&$goal['_role_guard_v3']!==vp3_role_guard_v3($user,$goal,'initiative.plan'))continue;
        if($goals===null)return true;
        $goals[(int)$row['id']]=$goal;
        if(count($goals)>=VP3_OB1_PARALLEL_V9)break;
    }
    return !empty($goals);
}

/** Under the owner lock, leave one durable wake for the next free sweep.
 * Staged reports and inspections stay in their own inboxes. Never overwrite a
 * queued payload or its assignment receipts with an unverified newer snapshot.
 * Missing checkpoints are already due. Explicit requests retain their own job. */
function vp3_ob1_defer_automatic_v1(PDO $pdo,array $user,array $binding,?array $selectedRefs,?array &$pending=null):bool
{
    if($selectedRefs!==null||!vp3_ob1_assessment_pending_v1($pdo,$user,$binding,routineOnly:true,goals:$pending))return false;
    if($pending!==null&&count($pending)<VP3_OB1_PARALLEL_V9)return false;
    vp3_initiative_brainstorm_wake_changed_v1($pdo,(int)$user['id'],$binding);
    return true;
}

/** Keep already assigned inspections attached to their exact, runnable review.
 * OB1 reads the latest inspection inbox at execution. A repeated sweep must
 * not keep replacing that link before the original review has a turn. */
function vp3_ob1_unassigned_handoffs_v1(PDO $pdo,array $user,array $binding,array $cycle,int $now):array
{
    $due=$cycle['due']??[];
    $pending=[];
    foreach($due as $role){
        $entry=$cycle['specialists'][$role]??[];
        $run=$entry['assessment_run_id']??null;
        if(($entry['assignment']??null)==='queued'&&is_int($run)&&$run>0)$pending[$run][]=$role;
    }
    if(!$pending)return $due;
    require_once __DIR__.'/agent-coordination-schedule-v1.php';
    $ready=vp3_initiative_job_due_sql_v1($pdo,dispatch:true);
    $scope=vp3_initiative_queue_scope_sql_v1($pdo);
    $created=vp3_initiative_db_wall_epoch_sql_v1($pdo,'r.created_at');
    $marks=implode(',',array_fill(0,count($pending),'?'));
    $q=$pdo->prepare("SELECT r.id,r.goal,r.status,r.next_attempt_at,$created AS created_epoch
        FROM agent_workflow_runs r WHERE r.id IN ($marks) AND $scope
            AND r.workflow_type='initiative' AND r.capability_key='initiative.plan' AND r.status='approved'
            AND r.approval_status IN ('approved','not_required') AND COALESCE(r.lease_owner,'')='' AND $ready
            AND EXISTS (SELECT 1 FROM agent_workflow_actions a WHERE a.run_id=r.id AND a.owner_user_id=r.owner_user_id
                AND a.status='queued' AND a.sequence_no=1 AND a.action_key='initiative.plan'
                AND a.capability_key='initiative.plan' AND a.execution_target='cloud')");
    $q->execute([...array_keys($pending),(int)$user['id'],(string)vp3_initiative_binding_agent_v1($binding),
        (string)$binding['conversation_id'],$binding['revision']]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach(vp3_initiative_dispatch_budget_v1($pdo,$user,$rows) as $row){
        // Never hold an inspection past the next ordinary five-minute review.
        $at=(int)$row['created_epoch']?:agent_job_utc_timestamp_v1900($row['next_attempt_at']);
        if($at<=$now-300||$at>$now)continue;
        $goal=json_decode((string)$row['goal'],true);
        if(($goal['binding']??null)!==$binding||isset($goal['opportunity_lane'])||isset($goal['report_only'])
            ||!is_array($goal['idle_specialist_reviews']??null)
            ||(isset($goal['_role_guard_v3'])&&$goal['_role_guard_v3']!==vp3_role_guard_v3($user,$goal,'initiative.plan')))continue;
        foreach($pending[(int)$row['id']] as $role){
            if(in_array($role,$goal['idle_specialist_reviews'],true))$due=array_diff($due,[$role]);
        }
    }
    return array_values($due);
}

/** Read a receipt-backed assignment cycle. No model, source scan, mutation or provider request. */
function vp3_ob1_executive_cycle_v1(PDO $pdo,array $user,array $binding,?array &$progress=null): ?array
{
    if(!agent_job_engine_schema_ready_v1900($pdo))return null;
    $fallback=null;$open=[];
    $page=vp3_initiative_runtime_assessment_rows_v1($pdo,(int)$user['id'],
        vp3_initiative_binding_agent_v1($binding),$binding,true,false,assignmentsOnly:true);
    $active=array_filter($page,static fn($r)=>!empty($r['active_parent']));
    $total=count($active);
    if($active){
        // Keep the earliest risk visible while a second, ID-ordered page
        // advances through the remaining active obligations after each commit.
        if($progress!==null&&count($active)>3){
            $cursor=$progress['parents']??0;
            $extra=vp3_initiative_runtime_assessment_rows_v1($pdo,(int)$user['id'],
                vp3_initiative_binding_agent_v1($binding),$binding,true,false,assignmentsOnly:true,
                afterParent:$cursor);
            $page=array_values(array_column([reset($active),...$extra,...$page],null,'id'));
        }
        if(count($active)>=25){
            $total=(int)reset($active)['open_total'];
        }
    }
    foreach($page as $row){
        if($open&&empty($row['active_parent']))break;
        $goal=json_decode((string)$row['goal'],true);
        if(isset($goal['opportunity_lane']))continue;
        $assessment=vp3_initiative_runtime_assessment_v1($row);
        if($assessment===null)continue;
        $ids=json_decode((string)$row['result_json'],true)['ob1_assignment_run_ids']??null;
        if(!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)!==$assessment['queued']
            ||count(array_unique($ids))!==count($ids)||array_filter($ids,static fn(mixed $id):bool=>!is_int($id)||$id<1))continue;
        $children=vp3_ob1_executive_rows_v1($pdo,$user,$binding,(int)$row['id'],$ids);
        $children=array_values(array_filter($children,static fn(array $child):bool=>in_array((int)$child['id'],$ids,true)));
        $counts=array_fill_keys(['queued','working','prepared','failed','unverified','waiting_owner','cancelled'],0);
        $specialists=[];
        foreach($children as $child){
            $state=vp3_ob1_executive_state_v1($child,time());++$counts[$state];
            $id=vp3_initiative_goal_specialist_v1(json_decode((string)$child['goal'],true))??'ob1';
            $specialists[$id]??=[];$specialists[$id][$state]=($specialists[$id][$state]??0)+1;
        }
        if(count($children)!==count($ids)){
            // Missing or extra rows cannot turn an incomplete projection into a success.
            $counts['unverified']+=count($ids)-count($children);
        }
        $state=$counts['failed']||$counts['unverified']?'needs_review':
            ($counts['working']||$counts['queued']?'in_progress':($counts['waiting_owner']?'waiting_owner':'prepared'));
        if($counts['cancelled']&&$state==='prepared')$state='closed';
        $cycle=['assessment_run_id'=>(int)$row['id'],'assigned'=>$assessment['queued'],'state'=>$state,
            'counts'=>$counts,'specialists'=>$specialists,'assessed_at'=>$assessment['at']];
        $fallback??=$cycle;
        // Do not lose unfinished older assignments merely because a newer assessment was idle.
        if(in_array($state,['needs_review','in_progress','waiting_owner'],true)){
            if((int)($row['active_deadline']??0)>0)$cycle['deadline_at']=(int)$row['active_deadline'];
            if($progress!==null&&$open&&isset($cursor)&&$row['id']>$cursor)$progress['parents']=(int)$row['id'];
            $open[]=$cycle;
            if(count($open)>=3)break;
        }
    }
    if(!$open)return $fallback;
    if(isset($cursor)&&count($extra)<3)$progress['parents']=0;
    $first=array_shift($open);
    if($open)$first['other_active']=$open;
    if($total>1)$first['outside_verified_sample']=max(0,$total-count($open)-1);
    return $first;
}
/** Add independent work to the same fair owner sweep. The predicate only selects owners.
 * The locked worker and the native readers repeat every permission and evidence check.
 */
function vp3_ob1_due_clause_v4(PDO $db,int $now,string $floor,array &$values):string
{
    if(!vp3_role_ready_v3($db))return '';
    $json="CASE WHEN JSON_VALID(p.metadata_json) THEN p.metadata_json ELSE '{}' END";
    $revision="JSON_EXTRACT($json,'$.revision')";
    if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$revision="JSON_UNQUOTE($revision)";
    $binding="d.owner_id=p.user_id AND d.agent_id=COALESCE(p.user_agent_id,0)
        AND d.chat_id=CAST(JSON_EXTRACT($json,'$.conversation_id') AS UNSIGNED) AND d.policy_revision=$revision";
    $clauses=["(s.last_seen_at<? AND EXISTS(SELECT 1 FROM vp3_role_journal_v3 d WHERE $binding
        AND d.kind='report' AND d.ob1_epoch=0 AND d.status='verified' AND d.expiry_epoch>? AND d.observed_epoch>?))"];
    array_push($values,$floor,$now,$now-1800);
    $clauses[]="(s.last_seen_at<? AND EXISTS(SELECT 1 FROM vp3_role_journal_v3 d WHERE $binding AND "
        .VP3_INSPECTION_OPEN_V7." AND d.observed_epoch<=?))";
    array_push($values,$floor,$now,$now-VP3_INSPECTION_WAIT_V7);
    if(schema_metadata_column_exists($db,'vp3_ob1_decisions_v4','due_epoch')){
        $clauses[]="EXISTS(SELECT 1 FROM vp3_ob1_decisions_v4 d WHERE $binding
            AND d.disposition<>'withdrawn' AND d.due_epoch<=? AND d.expiry_epoch>?)";
        array_push($values,$now,$now);
    }
    if(schema_metadata_column_exists($db,'vp3_report_attention_v8','due_epoch')){
        $clauses[]="EXISTS(SELECT 1 FROM vp3_owner_decisions_v6 d JOIN vp3_report_attention_v8 a
            ON a.decision_id=d.decision_id WHERE $binding AND d.kind='report' AND d.message_id=0
            AND a.due_epoch>0 AND a.due_epoch<=? AND d.expiry_epoch>?)";
        array_push($values,$now,$now);
    }
    // A newly completed important scan can wake only the linked private Main Feed.
    // A counter is not message coverage. The grant and connection are verified by Gmail.
    if(schema_metadata_column_exists($db,'agent_email_matter_scans_v1','important')
        &&schema_metadata_table_exists($db,'agent_main_feeds_v1')){
        $clauses[]="EXISTS(SELECT 1 FROM agent_email_matter_scans_v1 e
            JOIN agent_main_feeds_v1 f ON f.owner_user_id=e.owner_user_id
            WHERE e.owner_user_id=p.user_id AND e.important>0 AND e.completed_at>s.last_seen_at
            AND e.completed_at>=? AND f.conversation_id=CAST(JSON_EXTRACT($json,'$.conversation_id') AS UNSIGNED))";
        $values[]=gmdate('Y-m-d H:i:s',$now-1800);
    }
    return ' OR '.implode(' OR ',$clauses);
}

/** Keep the executive's own review independent of a specialist's job or model slot. */
function vp3_ob1_questions_v4():string
{
    return 'Review existing commitments, owner preferences, unfinished work and contradictory evidence. '
        .'Look for useful adjustments across ordinary reports independently of the Brainstorm queue. '
        .'Consider deadlines, harm, confidence, relevance and whether the owner can act. A copied fact is one source. '
        .'Cite only supplied current sources. Counts are not proof of details. Preserve dissent and unresolved questions. '
        .'Propose a private option when justified. This review grants no permission to contact anyone or change a commitment.';
}
