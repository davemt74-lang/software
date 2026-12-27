<?php
declare(strict_types=1);

// Controlled model boundary, real SQLite scheduler, claims, receipts, scope and journal.
if(PHP_SAPI!=='cli'||!in_array($argv[1]??null,['--open','--closed'],true))exit(64);
$mode=substr($argv[1],2);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require_once dirname(__DIR__).'/includes/agent-owner-decisions-v6.php';
vp3_role_install_v3($pdo);
vp3_owner_install_v6($pdo);
$pdo->exec("ALTER TABLE users ADD COLUMN role TEXT; UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
if($mode==='closed')$pdo->exec('DELETE FROM agent_activity_state');
foreach(['work_priority'=>'INTEGER DEFAULT 0','pause_requested_at'=>'TEXT','paused_at'=>'TEXT','paused_from_status'=>'TEXT'] as $field=>$type)
    if(!column_exists('agent_workflow_runs',$field))$pdo->exec("ALTER TABLE agent_workflow_runs ADD COLUMN $field $type");
vp3_agent_memory_scope_set_current_v410(1,17);
$binding=vp3_initiative_policy_v1($one,17);
$scope=vp3_role_scope_v3($one,$binding);
$roles=array_keys(vp3_specialist_catalog_v1());
foreach($roles as $id)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
$now=time();
$time=$now+210;
$pdo->prepare('UPDATE initiative_scope_calendar SET starts_at=? WHERE owner_id=1')->execute([gmdate('Y-m-d H:i:s',$time)]);
$run=static fn()=>scope_runs(1,17,'initiative.plan');
$schedule=static function(bool $worker=false)use($pdo,$one){
    $pdo->exec("UPDATE agent_memory_items SET last_seen_at='2000-01-01 00:00:00' WHERE user_id=1 AND user_agent_id=17 AND memory_type='initiative_sweep' AND subject='last-review'");
    vp3_initiative_schedule_v1($pdo,$one,17,$worker,true);
};
$get=static fn($row)=>json_decode($row['goal'],true,32,JSON_THROW_ON_ERROR);
$schedule();
$first=$run()[0];
scope_check($get($first)['_deadline_v9']===$time&&$first['work_priority']==18,'A verified imminent calendar event advances a normal assessment');
$schedule();
scope_check(count($run())===1,'Unchanged assessments still coalesce');
$guard=scope_claim($one,(int)$first['id']);
$insert=static function($id,$due)use($taskInsert):void{
    $taskInsert->execute([$id,1,17,"Additional task $id","scheduler-$id",json_encode(['task_status'=>'open','due_at'=>gmdate('Y-m-d H:i:s',$due)])]);
};
$insert(1501,$now+1200);
$schedule();
$second=$run()[1];
scope_check(array_keys($get($second)['sources'])===['task:1501']&&$second['work_priority']==14,
    'A live executive lease leaves unrelated sources and their independent deadlines eligible');
$insert(1502,$now+300);
$schedule();
scope_check(count($run())===2&&$run()[0]['status']==='executing','The catch-up is bounded and preserves the original claim');
$model=static function(string $prompt,string $protocol)use($now):string{
    $packet=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);
    scope_check(array_column($packet['evidence'],'ref')===['task:1501']&&$packet['upcoming_deadlines_utc']===['task:1501'=>gmdate(DATE_ATOM,$now+1200)]
        &&!db()->inTransaction(),'Only the exact independent subject reaches the planner outside locks');
    return '{"jobs":[{"tool":"work.prepare_private","primary":"task:1501","refs":["task:1501"],"focus":"Review the current task","report":false}]}';
};
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,(int)$second['id']),$model,allowDelivery:false);
$child=scope_runs(1,17,'initiative.prepare')[0];
scope_check($result['ok']&&$get($child)['ob1_assessment_run_id']===(int)$second['id']&&$get($child)['_deadline_v9']===$now+1200
    &&$child['work_priority']==14,'The admitted assignment retains its own parent and deadline');
scope_check(vp3_initiative_execute_v1($pdo,$one,$guard,static fn()=>'{"jobs":[]}',allowDelivery:false)['ok'],
    'The first claim can commit independently after the second');
$schedule();
$prior=$run()[2];
scope_check($get($prior)['_deadline_v9']===$time,'The deferred third subject joins the next eligible assessment');
$pdo->exec("UPDATE agent_workflow_runs SET attempt_count=1,next_attempt_at=datetime('now','+60 seconds') WHERE id=".(int)$prior['id']);
$insert(1503,$now+250);
$schedule();
$fourth=$run()[3];
scope_check(array_keys($get($fourth)['sources'])===['task:1503']&&!agent_job_claim_run_v1900($pdo,$one,(int)$prior['id'],'cloud','checking-backoff'),
    'A retry cannot run early and cannot swallow new unrelated work');
scope_check(vp3_initiative_execute_v1($pdo,$one,scope_claim($one,(int)$fourth['id']),static fn()=>'{"jobs":[]}',allowDelivery:false)['ok'],
    'An independent turn executes while another review remains in backoff');
$pdo->exec('UPDATE agent_memory_items SET is_active=0 WHERE id=1503');
$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$one);
vp3_specialist_cycle_tick_v1($pdo,$one,$binding,time()-601);
$pdo->commit();
$seen=[];
for($n=0;$n<6&&count($seen)<28;$n++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    $results=[];
    foreach($claims as $id=>$claim)$results[$id]=vp3_review_result_v2($id,['coverage'=>[$id=>'ready'],'items'=>[]]);
    $seen+=vp3_review_commit_v2($pdo,$one,$binding,$claims,$results);
}
scope_check(count($seen)===28,'All 28 scoped specialist inspection receipts are available');
$pdo->exec("UPDATE vp3_role_journal_v3 SET observed_epoch=observed_epoch-31 WHERE kind='inspection'");
$schedule(true);
$brief=$run()[4];
scope_check(($get($brief)['ob1_brief_v9']??null)===true&&count($get($brief)['idle_specialist_reviews'])===28,
    'Unreviewed inspections have a separate turn while the ordinary plan is in backoff');
$briefModel=static function(string $json):string{
    $packet=json_decode($json,true,32,JSON_THROW_ON_ERROR);
    $histories=array_filter(array_column($packet['specialists'],'inspection_history'));
    scope_check(!$packet['evidence']&&!$packet['tools']&&!$packet['budget']['max_jobs']&&!$packet['budget']['max_opportunities']
        &&count($histories)===28,'The inspection-only turn gets the 28 histories and no authority to create assignments');
    return '{"jobs":[]}';
};
$before=scope_runs(1,17,'initiative.prepare');
$receipt=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,(int)$brief['id']),$briefModel,allowDelivery:false);
scope_check($receipt['ok']&&!vp3_role_waiting_v7($pdo,$scope,time())&&scope_runs(1,17,'initiative.prepare')===$before,
    'OB1 acknowledges all 28 through one verified receipt without duplicate assignments');
$native=$sources=[];
foreach($roles as $index=>$role){
    $key=hash('sha256','report-'.$role);
    $native[$key]=['specialist'=>$role,'state'=>'ready','summary'=>"ROLE $index"];
    $ref="candidate:$index";
    $sources[$ref]=['ref'=>$ref,'kind'=>'task','specialist'=>$role,'revision'=>hash('sha256',$ref)];
}
$native=[hash('sha256','busy')=>['specialist'=>$roles[0],'state'=>'ready','summary'=>'Earlier entry']]+$native;
$epochs=[];
vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],[],[],$epochs);
$authority=['report_keys'=>$native,'coverage'=>[]];
$keys=vp3_role_stage_v3($pdo,$one,$binding,$authority,time());
$batch=vp3_ob1_report_batch_v9($keys,$native);
$selected=[];
$reports=vp3_role_plan_reports_v3($pdo,$one,$binding,$epochs,array_values($native),$authority,null,$selected,$batch);
scope_check(count($selected)===8&&count(array_unique(array_column($reports,'specialist')))===8,
    'Eight distinct roles can fill one report review ahead of a repeat');
$cycle=['due'=>$roles];
vp3_ob1_disjoint_v9([['ob1_reports_v9'=>$batch,'idle_specialist_reviews'=>[$roles[1]]]],$keys,$cycle);
scope_check(count($keys)===21&&!array_intersect($keys,$batch)&&count($cycle['due'])===27,
    'A pending assessment reserves its reports and its own handoffs only');
$separate=[];
vp3_role_plan_reports_v3($pdo,$one,$binding,$epochs,array_values($native),$authority,null,$separate,vp3_ob1_report_batch_v9($keys,$native));
scope_check(count($separate)===8&&!array_intersect_key($selected,$separate),'Concurrent native batches are disjoint');
scope_check(!vp3_role_select_v3($pdo,$two,vp3_initiative_policy_v1($two,19),$native,$epochs,'ob1',8),
    'The role journal cannot cross owner or agent boundaries');
$old=getenv('VP3_INITIATIVE_MAX_JOBS');
putenv('VP3_INITIATIVE_MAX_JOBS');
$jobs=[];
foreach(array_slice($sources,0,8,true) as $ref=>$_)$jobs[]=['primary'=>$ref,'refs'=>[$ref],'tool'=>'work.prepare_private','report'=>false,'focus'=>'Read current evidence'];
$parse=static fn()=>vp3_initiative_plan_v1(json_encode(['jobs'=>$jobs]),$sources);
scope_check(vp3_initiative_limits_v1($sources)['max_jobs']===8&&count($parse())===8&&vp3_initiative_limits_v1()['max_jobs']===3,
    'The parser admits up to eight independent assignments without increasing ordinary discovery limits');
putenv('VP3_INITIATIVE_MAX_JOBS=2');
try{$parse();throw new RuntimeException('Configured job ceiling was ignored');}
catch(Vp3InitiativePlanValidationV1){scope_check(vp3_initiative_limits_v1($sources)['max_jobs']===2,'Explicit configuration remains authoritative');}
putenv($old===false?'VP3_INITIATIVE_MAX_JOBS':'VP3_INITIATIVE_MAX_JOBS='.$old);
scope_check(!scope_messages(),'Planning and private review cannot deliver a message');
echo "OB1_SCHEDULING_V9=PASS mode=$mode checks=$checks roles=29\n";
