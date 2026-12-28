<?php
declare(strict_types=1);

// Real policy, account, scope, workflow and receipt paths. No provider network.
if(PHP_SAPI!=='cli')exit(1);
$root=sys_get_temp_dir().'/vp3-wake-'.bin2hex(random_bytes(8));
define('STONEFELLOW_ROOT',$root);
require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once dirname(__DIR__).'/includes/agent-runtime-v125.php';
require_once dirname(__DIR__).'/includes/agent-cognitive-loop-v310.php';
require_once dirname(__DIR__).'/includes/request-performance.php';
require_once dirname(__DIR__).'/includes/agent-initiative-wake-v1.php';
register_shutdown_function(static function()use($root):void{
    if(!is_dir($root))return;
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){
        if($file->isDir()&&!$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());
    }
    rmdir($root);
});

scope_check(scope_control($one,17,170,'on','')['ok'],'enable private Chat');
$revision=vp3_initiative_policy_v1($one,17)['revision'];
$path=vp3_initiative_wake_path_v1(1,17,170);
$key=basename($path);
$submit=static fn(bool $private)=>vp3_initiative_wake_request_v1($pdo,$one,17,170,$revision,$private);
$state=static fn()=>vp3_initiative_wake_status_v1(1,17,170,$revision)['state'];
scope_check($state()==='idle'&&!is_dir($root),'reading status cannot create work');
scope_check($submit(true)['dispatch']==='scheduled_worker'&&$state()==='queued','no launcher leaves a scheduled wake');
$hint=vp3_initiative_wake_read_v1($path.'.pending');
scope_check(($submit(false)['reason']??null)==='queued'&&$hint['private']===true&&vp3_initiative_wake_read_v1($path.'.pending')===$hint,
    'duplicate active tabs cannot change private work to public delivery');
scope_check((fileperms($path.'.pending')&0777)===0600
    &&!array_diff(array_keys($hint),['owner','agent','cid','revision','private','queued','attempt']),'private file with only routing and timing metadata');
scope_check(vp3_initiative_wake_consume_v1($pdo,'../bad')==='invalid','malformed selector refused');
$guard=request_performance_tick_guard_v1(1,17,170,false);
scope_check($submit(true)['reason']==='already_running'&&vp3_initiative_wake_consume_v1($pdo,$key)==='busy','concurrent pass returns immediately');
fclose($guard);
$stale=$hint;$stale['queued']=time()-400;
vp3_initiative_wake_write_v1($path.'.pending',$stale);
scope_check(vp3_initiative_wake_consume_v1($pdo,$key)==='expired'&&$state()==='idle','expired wake never advances a job');

$submit(true);
$GLOBALS['imageDenied']=true;
vp3_initiative_wake_drain_v1($pdo);
unset($GLOBALS['imageDenied']);
scope_check($state()==='revoked'&&empty($GLOBALS['scopeInference']),'permissions rechecked at execution');
unlink($path.'.status');
$scopeModel=static fn(string $prompt,string $protocol):string=>'{"jobs":[]}';
vp3_initiative_schedule_v1($pdo,$one,17);
$submit(true);
vp3_initiative_wake_drain_v1($pdo);
scope_check($state()==='completed'&&count($GLOBALS['scopeInference'])===1,'one scheduled pass runs OB1 after a missed launch');
$assessment=vp3_initiative_runtime_assessments_v1($pdo,1,17,vp3_initiative_policy_v1($one,17),time());
scope_check(($assessment['latest_assessment_run']['status']??'')==='completed'
    &&$assessment['latest_assessment_run']['run_id']===($assessment['last_assessment']['run_id']??null),
    'verified assessment matches the latest run and its durable receipt');
scope_check(!file_exists($path.'.pending')&&vp3_initiative_wake_consume_v1($pdo,$key)==='absent'
    &&$submit(true)['reason']==='already_running'&&count($GLOBALS['scopeInference'])===1,'one claim and no duplicate provider request');
scope_check(vp3_minute_status_v1(time())['state']==='never_seen','Chat work cannot claim scheduled-worker recovery');
scope_check(vp3_initiative_wake_status_v1(2,17,170,$revision)['state']==='idle'
    &&vp3_initiative_wake_status_v1(1,17,170,str_repeat('b',32))['state']==='idle','no cross-owner or cross-revision status');
unlink($path.'.status');
$submit(false);
scope_command($one,17,170,'off');
vp3_initiative_wake_drain_v1($pdo);
scope_check($state()==='off'&&count($GLOBALS['scopeInference'])===1,'turning Initiative off stops an already queued pass');
// A real approval arriving between an ordinary wake and its pickup.
require_once dirname(__DIR__).'/includes/agent-initiative-response-v1.php';
scope_check(scope_control($one,17,170,'on',vp3_initiative_policy_v1($one,17)['revision'])['ok'],'re-enable current Chat');
$binding=vp3_initiative_policy_v1($one,17);
$revision=$binding['revision'];
// SQLite's reduced fixture omits the production created_at default.
$pdo->exec("CREATE TRIGGER set_created AFTER INSERT ON agent_workflow_runs WHEN NEW.created_at=''
    BEGIN UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP WHERE id=NEW.id; END;
    CREATE TRIGGER first_claim AFTER UPDATE OF status ON agent_workflow_runs WHEN NEW.status='executing' AND NEW.started_at=''
    BEGIN UPDATE agent_workflow_runs SET started_at=CURRENT_TIMESTAMP WHERE id=NEW.id; END");
$plan=scope_make_plan($one,17,'New launch objective');
$scopeModel=static function(string $prompt,string $protocol):string{
    if($protocol==='vp3.initiative-draft.v1')return '{"draft":"Prepare launch review questions from the private calendar."}';
    $ref=json_decode($prompt,true,16,JSON_THROW_ON_ERROR)['evidence'][0]['ref'];
    return json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],
        'focus'=>'Prepare the next concrete step from this evidence','report'=>true]]],JSON_THROW_ON_ERROR);
};
$before=count($scopeInference);
$pickup=static fn(int $id=0)=>vp3_initiative_wake_request_v1($pdo,$one,17,170,$revision,false,true,$id);
$pdo->beginTransaction();
scope_check(vp3_response_due_v1($pdo,1,17,$binding)===0,'uncommitted work is never eligible');
$pdo->rollBack();
scope_check($pickup($plan+100000)['reason']==='no_work'&&!file_exists($path.'.pending'),'a stale target cannot start unrelated work');
vp3_initiative_wake_request_v1($pdo,$one,17,170,$revision,true);
scope_check($pickup($plan)['dispatch']==='scheduled_worker','an existing wake promotes an approved assignment');
$hint=vp3_initiative_wake_read_v1($path.'.pending');
scope_check($hint['approval']===$plan&&$hint['private']&&!str_contains(json_encode($hint),'objective'),
    'target selection preserves private mode and omits the goal');
scope_check($pickup($plan)['reason']==='queued'&&vp3_initiative_wake_read_v1($path.'.pending')===$hint,
    'two tabs share exactly one scheduled token');
$scopeRouteBlocked=true;
scope_check(vp3_initiative_wake_consume_v1($pdo,$key)==='route_unavailable'&&count($scopeInference)===$before,
    'a blocked route remains blocked without a paid request');
$scopeRouteBlocked=false;
unlink($path.'.status');
vp3_initiative_wake_request_v1($pdo,$one,17,170,$revision,true,true,$plan);
$outcome=vp3_initiative_wake_consume_v1($pdo,$key);
$pass=vp3_initiative_wake_status_v1(1,17,170,$revision);
scope_check($outcome==='completed'&&($pass['run']??0)===$plan&&!empty($pass['child'])&&count($scopeInference)===$before+2,
    'OB1 and exactly one receipt-backed assignment complete in the same CLI wake');
scope_check($pass['dispatch_seconds']<=5&&$pass['work_seconds']>=0&&vp3_initiative_wake_consume_v1($pdo,$key)==='absent'
    &&$pickup($plan)['reason']==='no_work'&&count($scopeInference)===$before+2,'no replay after committed work');
$view=vp3_initiative_worker_health_v1($pdo,$one,17,170,includeProgress:true);
$timeline=array_column($view['execution_timeline'],null,'run_id');
scope_check($timeline[$plan]['receipt']&&$timeline[$pass['child']]['receipt']&&$timeline[$plan]['pickup_seconds']>=0
    &&isset($timeline[$pass['child']]['elapsed_seconds'])&&scope_messages()===[],'scoped timestamps and receipts without public delivery');
scope_check(!isset(vp3_initiative_worker_health_v1($pdo,$one,17,170)['execution_timeline'])
    &&!str_contains(json_encode($timeline),'calendar')&&!str_contains(json_encode($timeline),'lease'),
    'normal status reads omit the timeline and DDD omits private data');
$pdo->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
    ->execute([json_encode(['visible'=>true,'conversation_id'=>170],JSON_THROW_ON_ERROR)]);
scope_check($timeline[$pass['child']]['delivery']==='pending'&&vp3_initiative_deliver_pending_v1($pdo,$one,17),
    'private wake defers a requested delivery until Chat authorizes it');
$read=static fn()=>array_column(vp3_initiative_worker_health_v1($pdo,$one,17,170,includeProgress:true)['execution_timeline'],null,'run_id');
$sent=$read()[$pass['child']];
scope_check($sent['delivery']==='posted'&&$sent['message_id']>0&&isset($sent['posted_at'])&&count(scope_messages())===1,
    'DDD confirms delivery only from a matching receipt and persisted Chat message');
require __DIR__.'/fixtures/agent-protocol-clock-v1.php';
$pdo->exec("UPDATE chat_messages SET conversation_id=171 WHERE id=".$sent['message_id']);
scope_check($read()[$pass['child']]['delivery']==='unverified','a post in another Chat cannot certify delivery');
$pdo->exec("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=".$pass['child']);
$invalid=$read()[$pass['child']];
scope_check(!$invalid['receipt']&&!isset($invalid['finished_at'],$invalid['delivery']),'mismatched receipt cannot certify completion');
// The one-pass scheduler can hand off one child after releasing its
// runner lock, without creating a second polling loop.
define('VP3_SCHEDULE_SECONDS_V1',60);
$scheduled=scope_make_plan($one,17,'Quarterly planning');
$started=count($scopeInference);
scope_check(vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$scheduled),allowDelivery:false)['ok']
    &&!file_exists($path.'.pending'),'a short pass commits its assessment before dispatch');
$assigned=vp3_response_assignment_v1($pdo,1,17,$binding,$scheduled);
scope_check($assigned>0&&!vp3_response_assignment_v1($pdo,1,17,$binding,$plan),
    'a previous assessment cannot adopt a newly assigned job');
$receipt=$pdo->query("SELECT result_json FROM agent_workflow_receipts WHERE run_id=".$scheduled)->fetchColumn();
$replace=$pdo->prepare("UPDATE agent_workflow_receipts SET result_json=? WHERE run_id=?");
$replace->execute(['{}',$scheduled]);
scope_check(!vp3_response_assignment_v1($pdo,1,17,$binding,$scheduled),'handoff refuses a mismatched parent receipt');
$replace->execute([$receipt,$scheduled]);
vp3_response_minute_v1($pdo);
scope_check((vp3_initiative_wake_read_v1($path.'.pending')['approval']??0)===$assigned,'one scheduled hint for a committed assignment');
vp3_initiative_wake_drain_v1($pdo);
vp3_response_minute_v1($pdo);
scope_check(!file_exists($path.'.pending')&&count($scopeInference)===$started+2&&$read()[$assigned]['receipt'],
    'one scheduled drain completes its assignment without replay');
require_once dirname(__DIR__).'/includes/agent-initiative-brainstorm-specialist-v1.php';
$before=count($scopeInference);
$scopeModel=static function(string $prompt,string $protocol):string{
    if($protocol!=='vp3.initiative-plan.v1'||!str_contains($prompt,'Updated objective for Brainstorm'))
        throw new LogicException('Only fresh, authorized input may reach the creative worker.');
    return '{"jobs":[],"opportunities":[]}';
};
scope_check(vp3_brainstorm_schedule_v1($pdo,$one,$binding,null,$staleRun)==='queued'&&$staleRun>0,
    'a private Brainstorm job receives an exact durable identity');
$priority=$pdo->query("SELECT work_priority FROM agent_workflow_runs WHERE id=$staleRun")->fetchColumn();
scope_check((int)$priority===1,'Brainstorm starts at the same nonzero priority as casual check-ins');
$firstSynthetic=(int)$pdo->query('SELECT MAX(id) FROM agent_workflow_runs')->fetchColumn()+1;
try{
    $insert=$pdo->prepare("INSERT INTO agent_workflow_runs
        (owner_user_id,agent_id,source_kind,source_key,status,execution_target,capability_key,goal,work_priority,
        current_action_id,next_attempt_at,lease_expires_at,pause_requested_at)
        VALUES (1,17,'agent_initiative',?,'approved','cloud','initiative.prepare',?,10,NULL,NULL,NULL,NULL)");
    for($i=0;$i<28;$i++){
        $insert->execute(['routine-'.$i,json_encode(['binding'=>$binding])]);
        $last=(int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO agent_workflow_actions(run_id,owner_user_id,status,execution_target,sequence_no)
            VALUES ($last,1,'queued','cloud',1)");
    }
    $ordered=static fn()=>array_map('intval',array_column(vp3_initiative_runtime_runs_v1($pdo,1,17,$binding,
        pending:true,claimableOnly:true),'id'));
    scope_check(!in_array($staleRun,$ordered(),true)&&vp3_response_due_v1($pdo,1,17,$binding,$staleRun)===$staleRun,
        'an exact approved handoff survives a 28-job queue without jumping the general priority order');
    $pdo->exec("UPDATE agent_workflow_runs SET created_at=datetime('now','-65 seconds') WHERE id=$staleRun");
    scope_check($ordered()[0]===$staleRun,'an older brief joins regular work at the next minute');
    $pdo->exec("UPDATE agent_workflow_runs SET next_attempt_at=datetime('now','+5 minutes') WHERE id=$staleRun");
    scope_check(!vp3_response_due_v1($pdo,1,17,$binding,$staleRun),'an aged exact handoff still observes backoff');
    $pdo->exec("UPDATE agent_workflow_runs SET goal=json_set(goal,'$.opportunity_lane','curiosity_analysis'),
        created_at=datetime('now','-125 seconds') WHERE id=$last");
    scope_check($ordered()[0]===$last,'An overdue Curiosity review gets the same pickup as every specialist despite 27 new jobs.');
    $pdo->exec("UPDATE agent_workflow_runs SET next_attempt_at=datetime('now','+5 minutes') WHERE id=$last");
    scope_check(!in_array($last,$ordered(),true),'Common pickup priority does not bypass retry limits.');
}finally{
    $pdo->exec("DELETE FROM agent_workflow_actions WHERE run_id>=$firstSynthetic;
        DELETE FROM agent_workflow_runs WHERE id>=$firstSynthetic;
        UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP,next_attempt_at=CURRENT_TIMESTAMP WHERE id=$staleRun");
}
$pdo->exec("UPDATE initiative_scope_calendar SET title='Updated objective for Brainstorm' WHERE owner_id=1");
vp3_initiative_wake_request_v1($pdo,$one,17,170,$revision,true,true,$staleRun);
$state=vp3_initiative_wake_consume_v1($pdo,$key);
$pickupState=vp3_initiative_wake_status_v1(1,17,170,$revision);
$replacement=$pickupState['replacement']??0;
$updates=$read();
scope_check($state==='completed'&&$pickupState['run']===$staleRun&&$replacement>$staleRun
    &&$updates[$staleRun]['state']==='failed'&&$updates[$staleRun]['reason']==='source_changed'
    &&$updates[$replacement]['receipt']&&$updates[$replacement]['delivery']==='private',
    'fresh replacement completes in the same wake and leaves the rejected original intact');
scope_check(count($scopeInference)===$before+1&&vp3_initiative_wake_consume_v1($pdo,$key)==='absent',
    'no inference on the stale snapshot, one on the replacement, no duplicate delivery');
vp3_response_minute_v1($pdo);
scope_check(!file_exists($path.'.pending'),'a closed-Chat fallback cannot replay the completed replacement');
$pdo->exec("UPDATE initiative_scope_calendar SET title='Next private brief' WHERE owner_id=1");
scope_check(vp3_brainstorm_schedule_v1($pdo,$one,$binding,null,$queuedBrief)==='queued','next distinct private brief is admitted');
$pdo->exec("UPDATE initiative_scope_calendar SET title='Updated objective for Brainstorm again' WHERE owner_id=1");
$attempt=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$queuedBrief));
$next=$attempt['receipt']['replacement_run_id']??0;
scope_check(!$attempt['ok']&&$next>$queuedBrief&&count($scopeInference)===$before+1,
    'a short pass rejects stale sources before model transport');
vp3_response_minute_v1($pdo);
scope_check((vp3_initiative_wake_read_v1($path.'.pending')['approval']??0)===$next,
    'a closed Chat can pick up the committed new brief after the shared lock is released');
vp3_initiative_wake_drain_v1($pdo);
scope_check($read()[$next]['receipt']&&$read()[$next]['delivery']==='private'&&count($scopeInference)===$before+2
    &&vp3_initiative_wake_consume_v1($pdo,$key)==='absent','closed Chat completes the new private brief exactly once');

$pdo->exec("UPDATE initiative_scope_calendar SET title='Older revision A' WHERE owner_id=1");
scope_check(vp3_brainstorm_schedule_v1($pdo,$one,$binding,null,$original)==='queued','create the first real source revision');
$pdo->exec("UPDATE initiative_scope_calendar SET title='Older revision B' WHERE owner_id=1");
$stale=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$original));
$intermediate=$stale['receipt']['replacement_run_id']??0;
scope_check($intermediate>$original,'first preflight rejection commits a replacement');
$pdo->exec("UPDATE initiative_scope_calendar SET title='Updated objective for Brainstorm C' WHERE owner_id=1");
$before=count($scopeInference);
vp3_response_minute_v1($pdo,immediate:true);
$timeline=$read();
$latest=max(array_keys($timeline));
scope_check($latest>$intermediate&&$timeline[$intermediate]['reason']==='source_changed'
    &&$timeline[$latest]['receipt']&&$timeline[$latest]['delivery']==='private'&&count($scopeInference)===$before+1,
    'two successive source revisions complete one fresh private result without waiting another minute');
vp3_response_minute_v1($pdo,immediate:true);
scope_check(count($scopeInference)===$before+1&&!file_exists($path.'.pending'),'rechecking the runner cannot repeat that inference');
// Simulate a still-pending brief from the previous release. Use the actual
// Cloud claim query with one available slot and a newer ordinary job.
$pdo->exec("UPDATE initiative_scope_calendar SET title='Pre-upgrade queued brief' WHERE owner_id=1");
scope_check(vp3_brainstorm_schedule_v1($pdo,$one,$binding,null,$legacy)==='queued','queue a brief to test Cloud priority across upgrades');
$pdo->exec("UPDATE agent_workflow_runs SET work_priority=0,current_action_id=NULL,pause_requested_at=NULL,lease_expires_at=NULL,
    created_at=datetime('now','-75 seconds'),
    next_attempt_at=datetime('now','-75 seconds') WHERE id=$legacy");
$insert->execute(['new-normal',json_encode(['binding'=>$binding])]);
$later=(int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO agent_workflow_actions(run_id,owner_user_id,status,execution_target,sequence_no)
    VALUES ($later,1,'queued','cloud',1)");
$worker=agent_worker_cloud_worker_id_v1910(1);
$claim=agent_job_claim_next_v1900($pdo,$one,'cloud',$worker,1);
scope_check(($claim['run_id']??0)===$legacy,'the next Cloud claim also ages a priority-zero brief left over from an earlier release');
// Reproduce the deployed queue where a healthy minute sweep and repeated
// newer arrivals left approved assessments and specialist jobs at zero attempts.
$scopeModel=static function(string $prompt,string $protocol):string{
    if($protocol==='vp3.initiative-draft.v1')return '{"draft":"Check the updated planning milestones."}';
    $ref=json_decode($prompt,true,16,JSON_THROW_ON_ERROR)['evidence'][0]['ref'];
    return json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],
        'focus'=>'Prepare calendar milestones from this evidence','report'=>false]]],JSON_THROW_ON_ERROR);
};
$overdue=scope_make_plan($one,17,'Overdue planning assessment');
$calls=count($scopeInference);
$posts=count(scope_messages());
$attempts=static fn(int $id)=>(int)db()->query("SELECT attempt_count FROM agent_workflow_runs WHERE id=$id")->fetchColumn();
vp3_response_minute_v1($pdo,immediate:true);
scope_check(!$attempts($overdue),'normal pickup gets the first two minutes');
$pdo->exec("UPDATE agent_workflow_runs SET created_at=datetime('now','-750 seconds') WHERE id=$overdue");
$pdo->exec("UPDATE agent_workflow_actions SET available_at=datetime('now','+10 minutes') WHERE run_id=$overdue");
vp3_response_minute_v1($pdo,immediate:true);
scope_check(!$attempts($overdue),'overdue pickup respects individual action backoff');
$pdo->exec("UPDATE agent_workflow_actions SET available_at=UTC_TIMESTAMP() WHERE run_id=$overdue");
$guard=request_performance_tick_guard_v1(1,17,170,false);
vp3_response_minute_v1($pdo,immediate:true);
fclose($guard);
scope_check(!$attempts($overdue),'overdue pickup does not race a live Chat tick');
$scopeRouteBlocked=true;
vp3_response_minute_v1($pdo,immediate:true);
$scopeRouteBlocked=false;
scope_check(!$attempts($overdue)&&count($scopeInference)===$calls,'a blocked provider never spends an overdue attempt');
// A completed parent with no remaining child must not consume this slot.
vp3_response_minute_v1($pdo,$one,$binding,$scheduled);
vp3_response_minute_v1($pdo,immediate:true);
scope_check($attempts($overdue)===1&&count($scopeInference)===$calls+1&&!empty($read()[$overdue]['receipt']),
    'an unused continuation slot picks up a 750-second-old assessment with zero attempts');
$waitingChild=vp3_response_assignment_v1($pdo,1,17,$binding,$overdue);
scope_check($waitingChild>0&&!$attempts($waitingChild),'the additional pass is bounded to one job');
$pdo->exec("UPDATE agent_workflow_runs SET created_at=datetime('now','-394 seconds'),pause_requested_at=CURRENT_TIMESTAMP WHERE id=$waitingChild");
vp3_response_minute_v1($pdo,immediate:true);
scope_check(!$attempts($waitingChild),'a paused specialist remains paused');
$pdo->exec("UPDATE agent_workflow_runs SET pause_requested_at=NULL WHERE id=$waitingChild");
vp3_response_minute_v1($pdo,immediate:true);
vp3_response_minute_v1($pdo,immediate:true);
scope_check($attempts($waitingChild)===1&&count($scopeInference)===$calls+2&&count(scope_messages())===$posts
    &&($read()[$waitingChild]['delivery']??null)==='private','a waiting specialist runs once without posting or repeating the assessment');
echo "CHAT_BACKGROUND_WAKE_V1=PASS ($checks cases)\n";
