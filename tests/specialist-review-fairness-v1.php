<?php
declare(strict_types=1);

// Disposable SQLite only. No worker loop, provider, live destination or waiting.
require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/agent-work-protocol-v1.php';
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')throw new LogicException('Expected SQLite');
scope_command($one,17,170,'on');
vp3_agent_memory_scope_set_current_v410(1,17);
$binding=vp3_initiative_policy_v1($one,17);
$access=vp3_specialist_cycle_access_v1($pdo,$one);
$row=vp3_review_initial_v2(vp3_specialist_runtime_stamp_v1($access['research']),time()-4000);
$row['failures']=4;
$inspect=static function(string $version,array $options=[])use($pdo,$one,$binding,&$row):array{
    $at=vp3_review_eligible_at_v2($row);
    $lease=vp3_review_claim_v2($row,$at);
    $result=$options+['role'=>'research','coverage'=>'limited','found'=>1,'evidence'=>hash('sha256',$version)];
    if(!$lease||!vp3_review_finish_v2($row,$lease,$result,$at+1))throw new RuntimeException('Inspection failed');
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    vp3_review_save_v2($pdo,$one,17,['specialists'=>['research'=>$row],'binding_revision'=>$binding['revision'],
        'next_review_epoch'=>vp3_review_eligible_at_v2($row)]);
    $pdo->commit();
    $state=vp3_review_handoffs_v2($pdo,$one,$binding);
    $row=$state['specialists']['research'];
    return [!empty($state['inspection_due']),$row['retry_epoch']-($at+1)];
};
scope_check($inspect('a')===[true,60]&&!$row['checked_epoch']&&!isset($row['evidence']),
    'changed incomplete findings wake OB1 and shorten backoff without claiming a full read');
$first=$row['partial_epoch'];
scope_check($inspect('a')===[false,300]&&$row['partial_epoch']===$first,
    'the same persisted evidence does not accelerate the next inspection');
scope_check($inspect('b',['reader_fault'=>['stage'=>'inspection','code'=>'storage_error']])===[false,300]
    &&$inspect('b',['coverage_detail'=>['pages'=>'limited']])===[false,300]
    &&$inspect('b',['found'=>0])===[false,300]&&$inspect('b',['more_records'=>true])===[false,30],
    'faults, empty results and pagination cannot claim a changed finding');
scope_check($inspect('b')===[true,30]&&$row['partial_epoch']>$first,'a genuinely new fingerprint accelerates once');
$inspect('c',['coverage'=>'ready']);
scope_check($row['checked_epoch']>0&&!isset($row['partial_evidence'])&&!isset($row['partial_epoch']),
    'verified coverage retires partial tracking');

scope_check(agent_job_control_ready_v1900($pdo),'the actual priority picker is installed');
$pdo->exec("UPDATE agent_workflow_runs SET status='cancelled' WHERE owner_user_id=1");
$enqueue=static function(string $key,int $priority,int $seconds,string $lane='curiosity_analysis')use($pdo,$binding):int{
    $time=gmdate('Y-m-d H:i:s',time()-$seconds);
    $pdo->prepare("INSERT INTO agent_workflow_runs
        (owner_user_id,agent_id,source_kind,source_key,status,execution_target,capability_key,goal,work_priority,
        created_at,current_action_id,next_attempt_at,lease_expires_at,pause_requested_at)
        VALUES(1,17,'agent_initiative',?,'approved','cloud','initiative.prepare',?,?,?,NULL,?,NULL,NULL)")
        ->execute([$key,json_encode(['binding'=>$binding,'opportunity_lane'=>$lane],JSON_THROW_ON_ERROR),$priority,$time,$time]);
    $id=(int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO agent_workflow_actions(run_id,owner_user_id,status,execution_target,sequence_no)
        VALUES ($id,1,'queued','cloud',1)");
    return $id;
};
$age=VP3_AGENT_PICKUP_SECONDS_V1;
$early=$enqueue('fresh',0,10);
$regular=$enqueue('normal',10,5,'research');
$aged=$enqueue('old',0,$age+30);
$agedPlan=$enqueue('old-plan',5,$age+10,'research');
$pdo->exec("UPDATE agent_workflow_runs SET capability_key='initiative.plan' WHERE id=$agedPlan");
$brief=$enqueue('early-brief',1,75,'brainstorm');
$urgent=$enqueue('urgent',20,1,'research');
$paused=$enqueue('paused',8,$age+100);
$backoff=$enqueue('retry',5,$age+200);
$pdo->exec("UPDATE agent_workflow_runs SET pause_requested_at=CURRENT_TIMESTAMP WHERE id=$paused;
    UPDATE agent_workflow_runs SET next_attempt_at='2099-01-01 00:00:00' WHERE id=$backoff");
foreach(['urgent'=>$urgent,'aged Curiosity'=>$aged,'aged assessment'=>$agedPlan,'early Brainstorm'=>$brief,
    'regular'=>$regular,'fresh'=>$early] as $label=>$expected){
    $claim=agent_job_claim_next_v1900($pdo,$one,'cloud',agent_worker_cloud_worker_id_v1910(1),1);
    scope_check(($claim['run_id']??0)===$expected,"one-slot Cloud queue selects $label work in order");
}
scope_check(!agent_job_claim_next_v1900($pdo,$one,'cloud',agent_worker_cloud_worker_id_v1910(1),1)
    &&(int)$pdo->query("SELECT work_priority FROM agent_workflow_runs WHERE id=$aged")->fetchColumn()===0,
    'aging respects pause, future retry, held leases and stored priority');
echo "SPECIALIST_REVIEW_FAIRNESS_V1=PASS ($checks cases)\n";
