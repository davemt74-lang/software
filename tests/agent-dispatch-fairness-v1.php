<?php
declare(strict_types=1);

// Disposable SQLite with the real policy, claimant and signed-off OB1 receipts.
if(PHP_SAPI!=='cli')exit(64);
$root=sys_get_temp_dir().'/vp3-dispatch-'.bin2hex(random_bytes(8));
define('STONEFELLOW_ROOT',$root);
require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once dirname(__DIR__).'/includes/agent-runtime-v125.php';
require_once dirname(__DIR__).'/includes/request-performance.php';
require_once dirname(__DIR__).'/includes/agent-initiative-wake-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-response-v1.php';
require_once dirname(__DIR__).'/includes/agent-ob1-executive-v1.php';
register_shutdown_function(static function()use($root):void{
    if(!is_dir($root))return;
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){
        if($file->isDir()&&!$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());
    }
    rmdir($root);
});
scope_command($one,17,170,'on');
$binding=vp3_initiative_policy_v1($one,17);
$pdo->exec("UPDATE agent_workflow_runs SET status='cancelled' WHERE owner_user_id=1;
    CREATE TRIGGER dispatch_created AFTER INSERT ON agent_workflow_runs WHEN NEW.created_at=''
        BEGIN UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP WHERE id=NEW.id; END;
    CREATE TABLE agent_workflow_run_dependencies(owner_user_id INTEGER,run_id INTEGER,depends_on_run_id INTEGER)");
$job=static function(int $age,array $extra=[],string $cap='initiative.prepare')use($pdo,$binding):int{
    $at=gmdate('Y-m-d H:i:s',time()-$age);
    $goal=$extra+['binding'=>$binding,'tool'=>'work.prepare_private','primary'=>'task:55','focus'=>'never export PRIVATE'];
    $pdo->prepare("INSERT INTO agent_workflow_runs (owner_user_id,agent_id,source_kind,workflow_type,
        status,approval_status,execution_target,capability_key,goal,created_at,next_attempt_at,current_action_id,
        lease_expires_at,pause_requested_at) VALUES (1,17,'agent_initiative','initiative','approved',
        'not_required','cloud',?,?,?,?,NULL,NULL,NULL)")
        ->execute([$cap,json_encode($goal,JSON_THROW_ON_ERROR),$at,$at]);
    $id=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO agent_workflow_actions(run_id,owner_user_id,status,execution_target,sequence_no,action_key,capability_key)
        VALUES (?,1,'queued','cloud',1,?,?)")->execute([$id,$cap,$cap]);
    return $id;
};
$now=time();
$orphan=$job(400);
$hold=$job(390);
$dependency=$job(380);
$backoff=$job(370);
$waiting=$job(4670);
$paused=$job(800);
$lease=$job(900);
$planner=$job(130,['idle_specialist_reviews'=>['tasks','planning']],'initiative.plan');
$pdo->exec("DELETE FROM agent_workflow_actions WHERE run_id=$orphan;
    UPDATE agent_workflow_actions SET available_at=datetime('now','+15 minutes') WHERE run_id=$hold;
    UPDATE agent_workflow_runs SET next_attempt_at=datetime('now','+5 minutes') WHERE id=$backoff;
    UPDATE agent_workflow_runs SET pause_requested_at=CURRENT_TIMESTAMP WHERE id=$paused;
    UPDATE agent_workflow_runs SET lease_owner='PRIVATE',lease_expires_at=datetime('now','+2 minutes') WHERE id=$lease;
    INSERT INTO agent_workflow_run_dependencies VALUES (1,$dependency,$waiting)");
$roles=['due'=>['tasks','planning','research'],'specialists'=>array_fill_keys(['tasks','planning','research'],
    ['assignment'=>'queued','assessment_run_id'=>$planner])];
$unqueued=static fn()=>vp3_ob1_unassigned_handoffs_v1($pdo,$one,$binding,$roles,time());
scope_check($unqueued()===['research'],'only the shared assessment’s exact assigned roles wait for its result');
foreach(['pause_requested_at=CURRENT_TIMESTAMP',"next_attempt_at=datetime('now','+5 minutes')",
    "created_at=datetime('now','-6 minutes')","approval_status='pending'","status='failed'"] as $change){
    $pdo->beginTransaction();
    $pdo->exec("UPDATE agent_workflow_runs SET $change WHERE id=$planner");
    scope_check($unqueued()===$roles['due'],'another review can proceed with '.$change);
    $pdo->rollBack();
}
$pdo->beginTransaction();
$pdo->exec("DELETE FROM agent_workflow_actions WHERE run_id=$planner");
scope_check($unqueued()===$roles['due'],'a missing action cannot hold any specialist');
$pdo->rollBack();
$pdo->exec('PRAGMA query_only=ON');
$queue=vp3_response_queue_v1($pdo,$one,17,$binding,$now);
$byId=array_column($queue['rows'],null,'run_id');
scope_check($queue['inspected']===8&&!$queue['more']&&abs($queue['oldest_due_seconds']-4670)<=2
    &&$byId[$waiting]['reason']==='due'&&$byId[$waiting]['specialist']==='tasks'
    &&$byId[$planner]['specialist']==='ob1'&&!str_contains(json_encode($queue),'PRIVATE'),
    'DDD finds the old due task separately from the new OB1 assessment without leaking private fields');
scope_check($byId[$orphan]['reason']==='action_unavailable'&&$byId[$hold]['reason']==='action_backoff'
    &&$byId[$backoff]['reason']==='backoff'&&$byId[$dependency]['reason']==='dependency'
    &&$byId[$paused]['reason']==='pause'&&$byId[$lease]['reason']==='leased'
    &&$byId[$hold]['due_at']&&$byId[$hold]['due_seconds']===null,
    'DDD distinguishes action, dependency, pause, lease and retry holds without claiming eligible time');
scope_check(!vp3_response_queue_v1($pdo,$two,17,$binding,$now)
    &&!vp3_response_queue_v1($pdo,$one,18,$binding,$now)
    &&!vp3_response_queue_v1($pdo,$one,17,array_replace($binding,['conversation_id'=>171]),$now),
    'another owner, Agent or Chat cannot read the queue');
$pdo->exec('PRAGMA query_only=OFF');
$pdo->exec("INSERT INTO agent_workflow_action_dependencies(owner_user_id,run_id,action_id,depends_on_action_id)
    SELECT 1,$planner,a.id,b.id FROM agent_workflow_actions a,agent_workflow_actions b
    WHERE a.run_id=$planner AND b.run_id=$waiting");
scope_check(!vp3_response_due_v1($pdo,1,17,$binding,$planner)&&$unqueued()===$roles['due'],
    'an unfulfilled action dependency cannot block other OB1 reviews');
for($i=0;$i<35;$i++){
    $id=$job(5400);
    $pdo->exec("INSERT INTO agent_workflow_run_dependencies VALUES (1,$id,$waiting)");
    $job(1,['followthrough'=>['test'=>true]]);
}
scope_check(vp3_response_due_v1($pdo,1,17,$binding)===$waiting,
    '35 blocked older jobs and 35 fresh follow-ups cannot hide the 77-minute wait');
$review=vp3_response_queue_v1($pdo,$one,17,$binding,time());
scope_check($review['inspected']===29&&$review['more']&&$review['rows'][0]['run_id']===$waiting,
    'the bounded DDD window favors due work and reports truncation');
$pdo->exec("UPDATE agent_workflow_runs SET status='cancelled' WHERE owner_user_id=1");
define('VP3_SCHEDULE_SECONDS_V1',60);
$expired=array_replace($binding,['revision'=>str_repeat('e',32)]);
for($i=0;$i<68;$i++)$job(1500,['binding'=>$expired]);
for($i=0;$i<36;$i++)$job(1100,['tool'=>'topic.research']);
$current=$job(950);
scope_check(!vp3_response_waiting_candidate_v1($pdo)
    &&(vp3_response_waiting_candidate_v1($pdo)[2]??0)===$current,
    'the scheduled worker rotates beyond two stale pages and leaves multi-call research for its own turn');
$pdo->exec("UPDATE agent_workflow_runs SET status='cancelled' WHERE owner_user_id=1");
$plan=scope_make_plan($one,17,'Calendar revision for exact assignment');
$model=static function(string $prompt):string{
    $ref=json_decode($prompt,true,16,JSON_THROW_ON_ERROR)['evidence'][0]['ref'];
    return json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],
        'focus'=>'Prepare a short event checklist for the owner','report'=>false]]],JSON_THROW_ON_ERROR);
};
scope_check(vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$plan),$model,allowDelivery:false)['ok'],
    'real OB1 assessment completed');
$child=vp3_response_assignment_v1($pdo,1,17,$binding,$plan);
$pending=scope_make_plan($one,17,'Older calendar review');
$pdo->exec("UPDATE agent_workflow_runs SET created_at=datetime('now','-600 seconds') WHERE id=$pending");
$scopeModel=static fn():string=>'{"jobs":[]}';
$attempts=static fn(int $id)=>(int)db()->query("SELECT attempt_count FROM agent_workflow_runs WHERE id=$id")->fetchColumn();
vp3_response_minute_v1($pdo,immediate:true);
scope_check(!$attempts($pending)&&!$attempts($child)
    &&(vp3_initiative_wake_read_v1(vp3_initiative_wake_path_v1(1,17,170).'.pending')['approval']??0)===$child,
    'the first contested continuation reserves the immediate child handoff');
vp3_response_minute_v1($pdo,$one,$binding,$plan);
vp3_response_minute_v1($pdo,immediate:true);
scope_check($attempts($pending)===1&&!$attempts($child)&&count($scopeInference)===1,
    'the next contested continuation uses one existing slot to execute the aged job');
for($i=0;$i<30;$i++){
    $job(500,['ob1_assessment_run_id'=>$plan]);
    $finished=$job(20,[],'initiative.plan');
    $pdo->exec("UPDATE agent_workflow_runs SET status='completed' WHERE id=$finished;
        UPDATE agent_workflow_actions SET status='completed',completed_at=CURRENT_TIMESTAMP WHERE run_id=$finished");
}
scope_check($child>$plan&&vp3_response_assignment_v1($pdo,1,17,$binding,$plan)===$child,
    '30 newer assessments and 30 false child pointers cannot obscure the exact verified child');
$pdo->exec("UPDATE agent_workflow_actions SET available_at=datetime('now','+5 minutes') WHERE run_id=$child");
scope_check(!vp3_response_assignment_v1($pdo,1,17,$binding,$plan),
    'a held assignment cannot be replaced by another job with a forged parent pointer');
echo "AGENT_DISPATCH_FAIRNESS_V1=PASS ($checks cases)\n";
