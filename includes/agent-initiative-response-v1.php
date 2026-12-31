<?php
declare(strict_types=1);
require_once __DIR__.'/agent-work-protocol-v1.php';
require_once __DIR__.'/agent-initiative-fairness-v1.php';
require_once __DIR__.'/agent-ob1-strategy-v13.php';

/**
 * Pick only committed, due work from the same priority order as the existing
 * pump. A hint does not authorize a claim. Do not project a goal or a lease.
 */
function vp3_response_due_v1(PDO $pdo,int $owner,int $agent,array $binding,int $exact=0,int $parent=0,?string &$dueRole=null): int
{
    $dueRole=null;
    if($pdo->inTransaction()||empty($binding['enabled']))return 0;
    $runs=vp3_initiative_runtime_runs_v1($pdo,$owner,$agent,$binding,pending:true,claimableOnly:true,exactRun:$exact);
    foreach($runs as $run){
        $id=(int)$run['id'];
        if($run['status']!=='approved'||$id<1||($exact&&$id!==$exact)
            ||!empty($run['pause_requested_at'])||!empty($run['lease_owner'])||!empty($run['current_action_id']))continue;
        if($parent){
            $goal=json_decode((string)$run['goal'],true);
            if($run['capability_key']!=='initiative.prepare'||($goal['ob1_assessment_run_id']??null)!==$parent)continue;
            // Voice check-ins need the next live activity sample. Multi-call
            // research needs its own pass and transport budget.
            if(in_array($goal['tool']??null,['chat.check_in','topic.research'],true))continue;
        }
        if((int)$run['created_epoch']<=time()-VP3_AGENT_PICKUP_SECONDS_V1)$dueRole=vp3_initiative_fair_role_v1($run);
        return $id;
    }
    return 0;
}

/** One attempt per request and Chat. Rollbacks, superseded policies and already
 * claimed rows are discarded at shutdown. The HTTP process never runs a job. */
function vp3_response_after_commit_v1(PDO $pdo,array $user,array $binding,int $id):void
{
    static $scheduled=[];
    if(PHP_SAPI==='cli'||($_SERVER['REQUEST_METHOD']??'')!=='POST'||$id<1)return;
    $agent=vp3_initiative_binding_agent_v1($binding);
    $cid=$binding['conversation_id'];
    $revision=$binding['revision'];
    $key=$user['id'].'/'.$agent.'/'.$cid.'/'.$revision;
    if(isset($scheduled[$key])||count($scheduled)>=3)return;
    $scheduled[$key]=true;
    register_shutdown_function(static function()use($pdo,$user,$agent,$cid,$revision,$id):void{
        try{
            if($pdo->inTransaction())return;
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            require_once __DIR__.'/agent-initiative-runtime-v1.php';
            require_once __DIR__.'/request-performance.php';
            require_once __DIR__.'/agent-initiative-wake-v1.php';
            vp3_initiative_wake_request_v1($pdo,$user,$agent,$cid,$revision,true,true,$id);
        }catch(Throwable){
            // The durable queue and scheduled worker remain authoritative.
        }
    });
}

/** CLI only. Never use a stale approval to discover or start other work. */
function vp3_response_execute_v1(PDO $pdo,array $user,int $agent,int $cid,string $revision,int $runId,bool $deliver):array
{
    if(PHP_SAPI!=='cli'||$runId<1||$pdo->inTransaction())return ['ok'=>false,'reason'=>'blocked'];
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$cid,$revision,$runId,$deliver):array{
        $context=vp3_initiative_runtime_context_v1($pdo,$user,$agent,$cid);
        $binding=$context['policy'];
        if(empty($binding['enabled']))return ['ok'=>true,'reason'=>'off'];
        if(($binding['conversation_id']??null)!==$cid||($binding['revision']??null)!==$revision)
            throw new RuntimeException('Initiative settings changed.',409);
        $live=vp3_initiative_access_v1($pdo,$context['user'],$binding);
        $owner=(int)$live['id'];
        if(!has_permission('chat.access',$live))return ['ok'=>false,'reason'=>'blocked'];
        if(!vp3_response_due_v1($pdo,$owner,$agent,$binding,$runId,dueRole:$dueRole))return ['ok'=>true,'reason'=>'no_work'];
        if(!vp3_initiative_dispatch_budget_v1($pdo,$live,[['id'=>$runId,'status'=>'approved']]))
            return ['ok'=>false,'reason'=>'blocked'];
        $active=$pdo->prepare("SELECT COUNT(*) FROM agent_workflow_runs WHERE owner_user_id=? AND status='executing'
            AND lease_owner LIKE ? AND lease_expires_at>=UTC_TIMESTAMP()");
        $active->execute([$owner,'cloud:u'.$owner.':%']);
        if((int)$active->fetchColumn()>=4)return ['ok'=>true,'reason'=>'at_capacity'];
        // Preserve the saved-only path for locally verified findings. Block
        // model work until a real preflight approves the configured route.
        if(!function_exists('vp3_initiative_inference_health_v1'))require_once __DIR__.'/agent-initiative-model-v1.php';
        $route=vp3_initiative_inference_health_v1($pdo,$live,$agent,true,false);
        if(empty($route['ready'])){
            $saved=vp3_initiative_runtime_runs_v1($pdo,$owner,$agent,$binding,pending:true,savedOnly:true,coordinationOnly:true,claimableOnly:true,exactRun:$runId);
            if(!in_array($runId,array_map('intval',array_column($saved,'id')),true))
                return ['ok'=>false,'reason'=>$route['reason']??'blocked'];
        }
        $live=vp3_initiative_access_v1($pdo,$live,$binding);
        $claim=agent_job_claim_run_v1900($pdo,$live,$runId,'cloud',agent_worker_cloud_worker_id_v1910($owner),180);
        if(!$claim)return ['ok'=>true,'reason'=>'already_running'];
        $claimedAt=microtime(true);
        if($dueRole!==null)vp3_initiative_fair_claim_v1($owner,(string)($claim['action']['capability_key']??''),$dueRole);
        $beganAt=microtime(true);
        $result=vp3_initiative_execute_v1($pdo,$live,$claim,allowDelivery:$deliver,claimedAt:$claimedAt,dispatchOrigin:'continuation');
        if(is_file(__DIR__.'/ddd-windows-v10.php')){
            require_once __DIR__.'/ddd-windows-v10.php';
            vp3_ddd_observe_v10($owner,'jobs',$cid,$agent,$revision,(int)((microtime(true)-$beganAt)*1000),
                $claim['action']['capability_key']??'',['ok'=>!empty($result['ok']),'origin'=>'continuation','cause'=>'requested']+
                vp3_ddd_attempt_v13($claim,$result,$beganAt,$claimedAt,$dueRole??'ob1'));
        }
        $step=($claim['action']['capability_key']??'')==='initiative.plan'?'assessment':'preparation';
        return ['ok'=>!empty($result['ok']),'reason'=>$result['reason']??'failed','step'=>$step,'run_id'=>$runId]
            +array_intersect_key($result['receipt']??[],['replacement_run_id'=>true]);
    });
}

/**
 * The caller owns the Chat guard. A second revision may have arrived while a
 * first replacement was queued. Follow only a forward, freshly committed ID
 * from a pre-inference failure. No retries of provider calls or partial work.
 */
function vp3_response_refreshed_v1(PDO $pdo,array $user,int $agent,int $cid,string $revision,int $replacement):array
{
    $result=vp3_response_execute_v1($pdo,$user,$agent,$cid,$revision,$replacement,false);
    $next=$result['replacement_run_id']??null;
    if(empty($result['ok'])&&is_int($next)&&$next>$replacement)
        return vp3_response_execute_v1($pdo,$user,$agent,$cid,$revision,$next,false);
    return $result;
}

/** Follow one freshly assigned specialist, on the same CLI pass, after OB1
 * commits its result. No recursion, no sleep, no unrelated queue scan. */
function vp3_response_child_v1(PDO $pdo,array $user,int $agent,int $cid,string $revision,int $parent,bool $deliver):?array
{
    if(PHP_SAPI!=='cli'||$parent<=0||$pdo->inTransaction())return null;
    $binding=vp3_initiative_policy_v1($user,$agent);
    if(empty($binding['enabled'])||$binding['revision']!==$revision||$binding['conversation_id']!==$cid)return null;
    $child=vp3_response_assignment_v1($pdo,(int)$user['id'],$agent,$binding,$parent);
    if(!$child)return null;
    return vp3_response_execute_v1($pdo,$user,$agent,$cid,$revision,$child,$deliver);
}

/** Both sides of the handoff must agree. A reference inside a child goal alone
 * cannot turn another job into a continuation of a successful assessment. */
function vp3_response_assignment_v1(PDO $pdo,int $owner,int $agent,array $binding,int $parent):int
{
    if($parent<1||$pdo->inTransaction())return 0;
    // Fetch the actual parent before limiting the result and check only the
    // children named on its verified receipt (at most eight). Neither an
    // unrelated queue burst nor a forged parent pointer can hide the child.
    foreach(vp3_initiative_runtime_assessment_rows_v1($pdo,$owner,$agent,$binding,true,false,exactRun:$parent) as $row){
        if((int)$row['id']!==$parent)continue;
        $assessment=vp3_initiative_runtime_assessment_v1($row);
        $assigned=json_decode((string)$row['result_json'],true)['ob1_assignment_run_ids']??null;
        if(!$assessment||!is_array($assigned)||!array_is_list($assigned)||count($assigned)!==$assessment['queued']
            ||count(array_unique($assigned))!==count($assigned)
            ||array_filter($assigned,static fn($id)=>!is_int($id)||$id<=$parent))return 0;
        foreach($assigned as $child){
            if(vp3_response_due_v1($pdo,$owner,$agent,$binding,$child,$parent)===$child)return $child;
        }
    }
    return 0;
}

/**
 * At most one overdue private brief may use an otherwise empty CLI handoff.
 * Discovery does not authorize work. The engine alone recovers the lease,
 * enforces the attempt limit and sets BOTH deadlines. No expiry is a claim.
 */
function vp3_response_brief_candidates_v1(PDO $pdo):array
{
    if(PHP_SAPI!=='cli'||$pdo->inTransaction()||!agent_job_engine_schema_ready_v1900($pdo))return [];
    $control=agent_job_control_ready_v1900($pdo)?" AND TRIM(COALESCE(pause_requested_at,''))=''":'';
    $goal="CASE WHEN JSON_VALID(goal) THEN goal ELSE '{}' END";
    $lane="JSON_EXTRACT($goal,'$.opportunity_lane')";
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$lane="JSON_UNQUOTE($lane)";
    $q=$pdo->prepare("SELECT id,owner_user_id,goal,status FROM agent_workflow_runs
        WHERE source_kind='agent_initiative' AND capability_key='initiative.prepare' AND execution_target='cloud'
        AND ((status='executing' AND lease_expires_at<UTC_TIMESTAMP())
          OR (status='approved' AND last_error_class='lease_expired' AND next_attempt_at<=UTC_TIMESTAMP()
              AND current_action_id IS NULL $control))
        AND $lane='brainstorm' ORDER BY COALESCE(next_attempt_at,lease_expires_at),id LIMIT 3");
    $q->execute();
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_response_brief_retry_v1(PDO $pdo,array $user,array $row):?array
{
    $owner=(int)($user['id']??0);$id=(int)($row['id']??0);
    if(PHP_SAPI!=='cli'||$pdo->inTransaction()||$owner<1||$id<1||$owner!==(int)$row['owner_user_id'])return null;
    $goal=json_decode((string)$row['goal'],true);
    $policy=$goal['binding']??null;
    if(!is_array($policy)||($goal['tool']??null)!=='brainstorm.explore'||($goal['report']??null)!==false
        ||($goal['opportunity_lane']??null)!=='brainstorm'||empty($policy['enabled'])
        ||!is_int($policy['conversation_id']??null)||!is_string($policy['revision']??null))return null;
    if($row['status']==='executing'){
        agent_job_recover_expired_v1900($pdo,$user,1,$id);
        return null;
    }
    $agent=vp3_initiative_binding_agent_v1($policy);
    // A different worker may have claimed, finished or paused it since discovery.
    if(vp3_response_due_v1($pdo,$owner,$agent,$policy,$id)!==$id)return null;
    return [$user,$policy,0,$id];
}

/** On a scheduled continuation, look for one older job
 * that never reached a worker. Do not advance retries or repeat attempts.
 * Use SQL wall time for creation dates and UTC for leases and both due dates.
 * The ordinary claimant still checks permissions, dependencies and ownership. */
function vp3_response_waiting_candidate_v1(PDO $pdo):?array
{
    if(PHP_SAPI!=='cli'||!defined('VP3_SCHEDULE_SECONDS_V1')||$pdo->inTransaction()
        ||!agent_job_engine_schema_ready_v1900($pdo))return null;
    require_once __DIR__.'/agent-coordination-schedule-v1.php';
    $age=VP3_AGENT_PICKUP_SECONDS_V1;
    $cutoff=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?"datetime(CURRENT_TIMESTAMP,'-$age seconds')":"DATE_SUB(CURRENT_TIMESTAMP, INTERVAL $age SECOND)";
    $due=vp3_initiative_job_due_sql_v1($pdo,dispatch:true);
    $tool="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$.tool')";
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$tool="JSON_UNQUOTE($tool)";
    $deadline=agent_job_control_ready_v1900($pdo)?vp3_deadline_priority_sql_v9($pdo):'0';
    // The ordinary pickup-age guard must not delay a verified imminent
    // obligation behind an older job. Keep every due, lease and policy gate.
    $stamp="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$._deadline_v9')";
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$stamp="JSON_UNQUOTE($stamp)";
    $now=time();
    $imminent="(($deadline)>=18 AND CAST($stamp AS SIGNED) BETWEEN ".($now+1)." AND ".($now+600).")";
    $filter="r.source_kind='agent_initiative' AND r.workflow_type='initiative' AND r.execution_target='cloud'
        AND r.capability_key IN ('initiative.plan','initiative.prepare') AND r.status='approved'
        AND r.attempt_count=0 AND (r.created_at<=$cutoff OR $imminent)
        AND COALESCE(r.lease_owner,'')='' AND $due
        AND COALESCE($tool,'') NOT IN ('chat.check_in','topic.research')";
    // Rotate owners, even if the oldest one is currently blocked or offline.
    $owners=agent_job_fair_owners_v2($pdo,"SELECT r.owner_user_id,MIN(r.created_at) AS oldest FROM agent_workflow_runs r
        WHERE $filter GROUP BY r.owner_user_id ORDER BY oldest,r.owner_user_id",[],1,'initiative-waiting-owner');
    $id=(int)($owners[0]['owner_user_id']??0);
    if($id<1||!($user=agent_cognitive_loop_v310_user($id))||!has_permission('chat.access',$user))return null;
    // A retired binding or hard hold can occupy an entire page. Always look
    // at the oldest page first, then rotate one extra bounded page on a miss.
    $window='initiative-waiting-jobs:'.$id;
    // Equal urgency preserves the reserved turn of a job that already
    // reached pickup age. A newer imminent job may win on an earlier deadline.
    $fair="CASE WHEN ($deadline)>10 THEN ($deadline) ELSE 10 END DESC,
        CASE WHEN r.created_at<=$cutoff THEN 0 ELSE 1 END, ".vp3_initiative_fair_order_v1($pdo,$id,'1=1');
    $policies=[];
    foreach([0,max(32,agent_job_window_v2($window))] as $offset){
        $q=$pdo->prepare("SELECT r.id,r.agent_id,r.status,r.goal FROM agent_workflow_runs r
            WHERE r.owner_user_id=? AND $filter ORDER BY {$fair}r.created_at,r.id LIMIT 33 OFFSET $offset");
        $q->execute([$id]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>32;
        if($more)array_pop($rows);
        $rows=vp3_initiative_dispatch_budget_v1($pdo,$user,$rows);
        foreach($rows as $row){
            $agent=(int)$row['agent_id'];
            $goal=json_decode((string)$row['goal'],true);
            $binding=$goal['binding']??null;
            if(!is_array($binding)||empty($binding['enabled'])||!is_int($binding['conversation_id']??null)
                ||!is_string($binding['revision']??null)||$binding!==($policies[$agent]??=vp3_initiative_policy_v1($user,$agent)))continue;
            $run=(int)$row['id'];
            if(vp3_response_due_v1($pdo,$id,$agent,$binding,$run)===$run)return [$user,$binding,$run];
        }
        if(!$more){agent_job_window_v2($window,0);break;}
        if($offset)agent_job_window_v2($window,$offset+32);
    }
    return null;
}

/**
 * Keep one continuation per runner pass. A new private replacement takes
 * precedence over a general OB1 hint. On the scheduled CLI, use the same
 * Chat guard after releasing the runner lock, without waiting behind an
 * unrelated .pending file. A miss leaves the durable row claimable.
 */
function vp3_response_minute_v1(PDO $pdo,?array $user=null,?array $binding=null,int $parent=0,int $replacement=0,bool $immediate=false):void
{
    static $candidate=null;
    if(PHP_SAPI!=='cli'||(!defined('VP3_SCHEDULE_SECONDS_V1')&&!defined('VP3_CLOUD_RUNNER_ACTIVE_V1'))||$pdo->inTransaction())return;
    if($user!==null){
        if($binding!==null&&($parent>0||$replacement>0)&&(!$candidate||($replacement>0&&!$candidate[3])))
            $candidate=[$user,$binding,$parent,$replacement];
        return;
    }
    $child=null;
    if($candidate&&$immediate&&!$candidate[3]&&defined('VP3_SCHEDULE_SECONDS_V1')){
        // A completed assessment can legitimately create no eligible child.
        [$live,$policy,$id]=$candidate;
        $child=vp3_response_assignment_v1($pdo,(int)$live['id'],vp3_initiative_binding_agent_v1($policy),$policy,$id);
        if(!$child){$candidate=null;$child=null;}
    }
    if($immediate&&defined('VP3_SCHEDULE_SECONDS_V1')&&empty($candidate[3])){
        if(!$candidate){
            foreach(vp3_response_brief_candidates_v1($pdo) as $row){
                $owner=agent_cognitive_loop_v310_user((int)$row['owner_user_id']);
                if($owner&&($candidate=vp3_response_brief_retry_v1($pdo,$owner,$row)))break;
            }
        }
        // Repeated fresh assignments used to consume every continuation.
        // Alternate under contention, keeping the existing one-job budget.
        // A skipped hint never removes or restarts its durable assignment.
        $waiting=vp3_response_waiting_candidate_v1($pdo);
        if($waiting&&$candidate){
            $turn='initiative-waiting-turn:'.(int)$waiting[0]['id'];
            $older=agent_job_window_v2($turn)>0;
            agent_job_window_v2($turn,$older?0:1);
            if(!$older)$waiting=null;
        }
        if($waiting){
            [$owner,$scope,$run]=$waiting;
            $agent=vp3_initiative_binding_agent_v1($scope);
            $guard=request_performance_tick_guard_v1((int)$owner['id'],$agent,$scope['conversation_id'],false);
            if($guard){
                try{
                    vp3_response_execute_v1($pdo,$owner,$agent,$scope['conversation_id'],$scope['revision'],$run,false);
                }finally{
                    // Newly assigned children retain their own ordinary queue turns.
                    fclose($guard);
                    $candidate=null;
                }
                return;
            }
        }
    }
    if(!$candidate)return;
    [$live,$policy,$id,$replacement]=$candidate;
    $candidate=null;
    $agent=vp3_initiative_binding_agent_v1($policy);
    $child??=$replacement?:vp3_response_assignment_v1($pdo,(int)$live['id'],$agent,$policy,$id);
    if(!$child)return;
    $cid=$policy['conversation_id'];
    if($immediate&&$replacement){
        $guard=request_performance_tick_guard_v1((int)$live['id'],$agent,$cid,false);
        if(!$guard)return;
        try{
            vp3_response_refreshed_v1($pdo,$live,$agent,$cid,$policy['revision'],$replacement);
        }finally{
            fclose($guard);
            // The inner source check may itself have registered the second
            // revision. It was already considered in this bounded attempt.
            $candidate=null;
        }
        return;
    }
    vp3_initiative_wake_request_v1($pdo,$live,$agent,$cid,$policy['revision'],true,true,$child);
}

/** Same authenticated scope as the timeline, without a model call or any
 * writes. Due age is time since the latest recorded deadline, not proof
 * that this run was eligible throughout. The claimant rechecks all gates. */
function vp3_response_queue_v1(PDO $pdo,array $user,int $agent,array $policy,int $now):array
{
    $owner=(int)($user['id']??0);
    if($owner<=0||empty($policy['enabled'])||vp3_initiative_binding_agent_v1($policy)!==$agent
        ||$policy!==vp3_initiative_policy_v1($user,$agent))return [];
    require_once __DIR__.'/agent-coordination-schedule-v1.php';
    $scope=vp3_initiative_queue_scope_sql_v1($pdo);
    $created=vp3_initiative_db_wall_epoch_sql_v1($pdo,'r.created_at');
    $unblocked=vp3_initiative_job_unblocked_sql_v1($pdo);
    $paused=agent_job_control_ready_v1900($pdo)?"TRIM(COALESCE(r.pause_requested_at,''))<>''":'0';
    $rank=agent_job_control_ready_v1900($pdo)?vp3_deadline_priority_sql_v9($pdo):'0';
    $limit=count(vp3_agent_protocol_roles_v1());
    $q=$pdo->prepare("SELECT r.id,r.goal,r.capability_key,r.status,r.attempt_count,r.next_attempt_at,
        r.lease_expires_at,r.current_action_id,($paused) AS paused,$created AS created_epoch,
        (COALESCE(r.lease_owner,'')<>'') AS held,
        (COALESCE(r.lease_token,'')<>'' AND EXISTS (SELECT 1 FROM agent_workflow_actions active_action
            WHERE active_action.id=r.current_action_id AND active_action.owner_user_id=r.owner_user_id
            AND active_action.run_id=r.id AND active_action.status='executing' AND active_action.attempt_count>0
            AND active_action.execution_target='cloud' AND active_action.capability_key=r.capability_key)) AS executing,
        a.id AS action_id,a.execution_target AS target,a.available_at,($unblocked) AS unblocked,
        CASE WHEN r.status='approved' AND NOT ($paused) AND COALESCE(r.lease_owner,'')=''
            AND COALESCE(r.current_action_id,0)=0 AND (r.next_attempt_at IS NULL OR r.next_attempt_at<=UTC_TIMESTAMP())
            AND (r.lease_expires_at IS NULL OR r.lease_expires_at<UTC_TIMESTAMP())
            AND a.execution_target='cloud' AND (a.available_at IS NULL OR a.available_at<=UTC_TIMESTAMP())
            AND $unblocked THEN 0 ELSE 1 END AS held_order
        FROM agent_workflow_runs r LEFT JOIN agent_workflow_actions a ON a.id=(
            SELECT first_action.id FROM agent_workflow_actions first_action
            WHERE first_action.run_id=r.id AND first_action.owner_user_id=r.owner_user_id AND first_action.status='queued'
            ORDER BY first_action.sequence_no,first_action.id LIMIT 1)
        WHERE $scope AND r.status IN ('approved','executing')
        ORDER BY held_order,CASE WHEN ($rank)>10 THEN ($rank) ELSE 10 END DESC,r.created_at,r.id LIMIT ".($limit+1));
    $q->execute([$owner,(string)$agent,(string)$policy['conversation_id'],$policy['revision']]);
    $pending=$q->fetchAll(PDO::FETCH_ASSOC);
    $more=count($pending)>$limit;
    if($more)array_pop($pending);
    $pending=array_filter($pending,static fn(array $row):bool=>(json_decode($row['goal'],true)['binding']??null)===$policy);
    $allowed=array_fill_keys(array_column(vp3_initiative_dispatch_budget_v1($pdo,$user,$pending),'id'),true);
    $capacity=false;
    if($pending){
        $q=$pdo->prepare("SELECT COUNT(*) FROM agent_workflow_runs WHERE owner_user_id=? AND status='executing'
            AND lease_owner LIKE ? AND lease_expires_at>=UTC_TIMESTAMP()");
        $q->execute([$owner,'cloud:u'.$owner.':%']);
        $capacity=(int)$q->fetchColumn()>=4;
    }
    $rows=[];$oldest=null;
    foreach($pending as $run){
        $id=(int)$run['id'];
        $queued=(int)$run['created_epoch'];
        $retry=agent_job_utc_timestamp_v1900($run['next_attempt_at']);
        $action=agent_job_utc_timestamp_v1900($run['available_at']);
        $expiry=agent_job_utc_timestamp_v1900($run['lease_expires_at']);
        $due=max($retry,$action);
        $reason=match(true){
            !empty($run['paused'])=>'pause',
            $run['status']==='executing'=>match(true){
                $expiry<=0=>'unverified',$expiry<$now=>'lease_expired',
                !empty($run['held'])&&!empty($run['executing'])=>'active',default=>'unverified',
            },
            !empty($run['held'])||$expiry>=$now||!empty($run['current_action_id'])=>'leased',
            !$run['action_id']||$run['target']!=='cloud'=>'action_unavailable',
            $due>$now=>$retry>=$action?'backoff':'action_backoff',
            empty($run['unblocked'])=>'dependency',
            !isset($allowed[$id])=>'budget',
            $capacity=>'capacity',
            !empty($run['held_order'])=>'unverified',
            default=>'due',
        };
        $age=$queued>0&&$queued<=$now?$now-$queued:null;
        $wait=$reason==='due'&&$age!==null?$now-max($queued,$due):null;
        if($wait!==null)$oldest=max($oldest??0,$wait);
        $deadline=json_decode($run['goal'],true)['_deadline_v9']??null;
        $nextPass??=vp3_strategy_next_pass_v13($now);
        $timing=vp3_strategy_timing_v13($deadline,$now,max($nextPass,$due>$now?$due:0));
        $rows[]=['run_id'=>$id,'specialist'=>vp3_initiative_runtime_job_specialist_v1($run),
            'deadline_at'=>is_int($deadline)&&$deadline>0&&$deadline<100000000000?gmdate(DATE_ATOM,$deadline):null,
            'priority_reason'=>$timing['priority_reason'],
            'deadline_state'=>$timing['missed']?'missed':($timing['at_risk']?'at_risk':($timing['deadline_at']?'pending':'none')),
            'next_review_at'=>$timing['next_review_at']?gmdate(DATE_ATOM,$timing['next_review_at']):null,
            'kind'=>$run['capability_key']==='initiative.plan'?'assessment':'preparation',
            'state'=>$run['status'],'reason'=>$reason,'attempts'=>(int)$run['attempt_count'],
            'age_seconds'=>$age,'due_seconds'=>$wait,'due_at'=>$due>$now?gmdate(DATE_ATOM,$due):null];
    }
    return ['inspected'=>count($rows),'more'=>$more,'oldest_due_seconds'=>$oldest,'rows'=>$rows];
}

/** A bounded projection for the current authenticated DDD view. The caller
 * supplies the same exact policy-filtered rows as the work display. */
function vp3_response_timeline_v1(PDO $pdo,int $owner,int $agent,int $cid,array $runs,int $now,int $limit=8):array
{
    $rows=array_slice(array_column($runs,null,'id'),0,min(count(vp3_agent_protocol_roles_v1()),max(1,$limit)),true);
    if(!$rows)return [];
    $marks=implode(',',array_fill(0,count($rows),'?'));
    $q=$pdo->prepare("SELECT a.run_id,a.status,a.capability_key,a.attempt_count,a.completed_at,a.error_class,
            p.id AS proof,p.result_json FROM agent_workflow_actions a
        LEFT JOIN agent_workflow_receipts p ON p.owner_user_id=a.owner_user_id AND p.run_id=a.run_id
            AND p.action_id=a.id AND p.executor='cloud' AND p.attempt_no=a.attempt_count
            AND p.error_class=a.error_class AND p.status=a.status
            AND (HEX(p.result_json)=HEX(a.result_json) OR (p.result_json IS NULL AND a.result_json IS NULL))
        WHERE a.owner_user_id=? AND a.run_id IN ($marks) AND a.sequence_no=1 AND a.execution_target='cloud'");
    $q->execute([$owner,...array_keys($rows)]);
    $actions=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'run_id');
    $result=$posts=[];
    $date=static fn(int $at):string=>gmdate(DATE_ATOM,$at);
    foreach($rows as $id=>$run){
        if((int)$run['owner_user_id']!==$owner||(int)$run['agent_id']!==$agent
            ||(json_decode((string)$run['goal'],true)['binding']['conversation_id']??null)!==$cid)continue;
        $state=$run['status'];
        if(!in_array($state,['approved','executing','completed','failed','paused','cancelled','approval_pending','queued'],true))continue;
        $action=$actions[$id]??[];
        $entry=['run_id'=>(int)$id,'specialist'=>vp3_initiative_runtime_job_specialist_v1($run),
            'kind'=>$run['capability_key']==='initiative.plan'?'assessment':'preparation',
            'state'=>$state,'attempts'=>(int)$run['attempt_count'],'receipt'=>false];
        $queued=(int)($run['created_epoch']??0);
        $start=agent_job_utc_timestamp_v1900($run['started_at']??null);
        $end=agent_job_utc_timestamp_v1900($action['completed_at']??null);
        $due=agent_job_utc_timestamp_v1900($run['next_attempt_at']??null);
        if($queued>0&&$queued<=$now){
            $entry['queued_at']=$date($queued);
            if($start>=$queued&&$start<=$now)$entry['pickup_seconds']=$start-$queued;
            elseif(!$start&&$state==='approved'&&$due<=$now)$entry['waiting_seconds']=$now-max($queued,$due);
        }
        if($start>0&&$start<=$now)$entry['started_at']=$date($start);
        if($state==='approved'&&$due>$now)$entry['due_at']=$date($due);
        if($state==='approved'&&($action['status']??'')==='queued'
            &&($run['last_error_class']??'')==='lease_expired'&&($action['error_class']??'')==='lease_expired'
            &&(int)$action['attempt_count']===$entry['attempts']){
            $entry['retry']='lease_expired';
            if($due>0&&$due<=$now)$entry['waiting_seconds']=$now-$due;
        }
        if(in_array($state,['completed','failed'],true)&&!empty($action['proof'])&&$action['status']===$state
            &&$action['capability_key']===$run['capability_key']&&(int)$action['attempt_count']===$entry['attempts']
            &&($state==='completed'?($action['error_class']===''&&$end===agent_job_utc_timestamp_v1900($run['completed_at']??null)):
                ($action['error_class']!==''&&$action['error_class']===$run['last_error_class']))
            &&$end>0&&$end<=$now&&$end>=max($start,$queued)){
            $entry['receipt']=true;
            $entry['finished_at']=$date($end);
            if($start>0)$entry['elapsed_seconds']=$end-$start;
            $data=json_decode((string)$action['result_json'],true);
            if($state==='completed'&&$entry['kind']==='assessment'&&isset($data['ob1_leadership_v14'])){
                require_once __DIR__.'/agent-ob1-leadership-v14.php';
                $entry['leadership']=vp3_leadership_summary_v14($data['ob1_leadership_v14']);
            }
            if($state==='completed'&&$entry['kind']==='assessment'&&is_array($data['ob1_strategy_v13']??null)
                &&($strategy=vp3_strategy_safe_v13($data['ob1_strategy_v13'])))
                $entry['strategy']=array_diff_key($strategy,['case'=>true,'version'=>true]);
            $deadline=json_decode((string)($run['goal']??''),true)['_deadline_v9']??null;
            if(is_int($deadline)&&$deadline>0&&$deadline<100000000000){
                $entry['deadline_at']=$date($deadline);
                $entry['deadline_state']=$end>=$deadline?'missed':($state==='completed'?'finished_in_time':'incomplete');
            }
            if($state==='completed'&&$entry['kind']==='preparation'){
                $delivery=$data['initiative_delivery']??null;
                $entry['delivery']=in_array($delivery,['pending','private','withheld'],true)?$delivery:'unverified';
                if(is_array($data)&&($reason=vp3_agent_protocol_reason_v1($data)))$entry['delivery_reason']=$reason;
                $msg=$data['initiative_message_id']??null;
                if($delivery==='delivered'&&(is_int($msg)||is_string($msg))&&(int)$msg>0&&(string)(int)$msg===(string)$msg)
                    $posts[(int)$msg]=$id;
            }
            if($state==='failed')$entry['reason']=($data['failure_cause']??null)==='source_changed'
                ?'source_changed':vp3_initiative_tick_reason_v1($action['error_class']);
        }
        $result[$id]=$entry;
    }
    if($posts){
        $marks=implode(',',array_fill(0,count($posts),'?'));
        // The initiative writer uses gmdate(). A database session in MST
        // otherwise turns a real Chat post into a future, unverifiable one.
        $q=$pdo->prepare("SELECT m.id,m.context_json,m.created_at FROM chat_messages m
            JOIN chat_conversations c ON c.id=m.conversation_id AND c.user_id=?
            WHERE m.conversation_id=? AND m.role='assistant' AND m.user_id IS NULL AND m.id IN ($marks)");
        $q->execute([$owner,$cid,...array_keys($posts)]);
        foreach($q as $post){
            $id=$posts[(int)$post['id']];
            $info=json_decode((string)$post['context_json'],true);
            $work=$info['initiative_work']??null;
            $at=agent_job_utc_timestamp_v1900($post['created_at']);
            if(($info['source']??null)!=='agent_initiative'||($info['initiative_run_id']??null)!==$id
                ||($work['run_id']??null)!==$id||($work['owner_user_id']??null)!==$owner
                ||($work['agent_id']??null)!==$agent||($work['conversation_id']??null)!==$cid
                ||$at<=0||$at>$now||$at<(int)($rows[$id]['created_epoch']??0))continue;
            $result[$id]['delivery']='posted';
            $result[$id]['posted_at']=$date($at);
            $result[$id]['message_id']=(int)$post['id'];
        }
    }
    return array_values($result);
}


/** A bounded read for DDD when the full specialist scan is unavailable.
 * Use only the policy-scoped workflow rows and the usual receipt verifier.
 * No rerouting, claiming, provider activity or raw job fields. */
function vp3_response_checkpoint_v1(PDO $pdo,int $owner,int $agent,array $policy,int $now):array
{
    $cid=$policy['conversation_id']??0;
    if(empty($policy['enabled'])||!is_int($cid)||$cid<1||vp3_initiative_binding_agent_v1($policy)!==$agent)return [];
    $recent=vp3_initiative_runtime_runs_v1($pdo,$owner,$agent,$policy);
    $latest=[];
    foreach($recent as $run){
        $key=vp3_initiative_runtime_job_specialist_v1($run);
        if($key!==null)$latest[$key]??=$run;
    }
    if(!isset($latest['brainstorm'])){
        $brief=vp3_initiative_runtime_runs_v1($pdo,$owner,$agent,$policy,opportunityLane:'brainstorm');
        if($brief)$latest['brainstorm']=$brief[0];
    }
    return vp3_response_timeline_v1($pdo,$owner,$agent,$cid,array_values($latest),$now,count($latest));
}
