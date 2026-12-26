<?php
declare(strict_types=1);

// Native private worker, no live credentials, notification worker or provider.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ob1-management-v1.php';
require_once dirname(__DIR__).'/includes/ob1-management-rules-v1.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-sources-v1.php';
$pdo->exec("CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
    run_id INTEGER,specialist_key TEXT,service_key TEXT,service_job_key TEXT,source TEXT,service_status TEXT,usage_known INTEGER,
    total_tokens INTEGER,cost_currency TEXT,estimated_cost_micros INTEGER,created_at TEXT)");
[$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($pdo,$one,$binding);
$before=scope_messages();
for($round=0;$round<5;$round++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
$evidence=vp3_initiative_evidence_v1($pdo,$one,new DateTimeImmutable(),agentId:17);
$ref='calendar:event:1';$revision=$evidence[$ref]['revision'];$now=time();
$offer=vp3_owner_record_v6($pdo,$scope,'planning','opportunity',str_repeat('d',64),'topic',$epochs['planning'],
    'opportunity','high',$now-7200,$now+7200,0,sources:[$ref=>$revision],primary:$ref);
$pass=vp3_agent_loop_pass_v1($pdo,$one,$binding,time(),'timer');
scope_check(($pass['management']??null)==='saved','A healthy independent worker commits its own management checkpoint');
$now=time();$read=static fn()=>vp3_prod_report_v1($pdo,$one,17,170,24,time());
$r=$read();$m=$r['management'];
scope_check(count($m['reviews'])===29&&count(array_filter($m['reviews'],fn($review)=>$review['at']>0&&$review['next']!==''))===29,
    'All 28 self-evaluations and the OB1 assessment were recorded');
$loop=vp3_loop_load_v1($pdo,$scope,$epochs);
$history=vp3_mgmt_load_v1($pdo,$scope,$epochs);
$target=vp3_prod_id_v1($scope,'opportunity',$offer);
$assignment=array_values(array_filter($history['records'],static fn($x)=>$x['target']===$target))[0]??[];
scope_check(($assignment['action']??null)==='assign'&&$assignment['status']==='active'
    &&isset($loop['management']['priority']['planning'])&&$m['stats']['verified']===0,'Live aged opportunity targets a real specialist with no premature credit');
scope_check(vp3_mgmt_tick_v1($pdo,$live,$binding,$scope,$grants,$epochs,$loop)==='current','Duplicate turns do not generate new assignments');
$pdo->exec('PRAGMA query_only=ON');
$catalog=['planning'=>['review_access'=>['review'=>'eligible'],'current_sources'=>[$ref]]];
$hints=static fn($ev)=>vp3_mgmt_focus_v1($pdo,$live,$scope,$epochs,$catalog,$ev,$loop['management'],time());
scope_check(($hints($evidence)[0]['ref']??null)===$ref&&!$hints([$ref=>['revision'=>str_repeat('f',64)]]),
    'The next authorized planner sees only the exact current input');
scope_check($read()['management']===$m&&!str_contains(json_encode($m),$ref),'Reading DDD never drives work or shows raw source IDs');
$pdo->exec('PRAGMA query_only=OFF');

// Receipts from the same second cannot establish that the intervention happened first.
while(time()<=$m['at'])usleep(50000);
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$plan=(int)end($plans)['id'];$seen=[];
$job=['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],'focus'=>'Prepare a private calendar plan.','report'=>false];
$verified=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$plan),
    static function(string $prompt)use(&$seen,$job){
        $prompt=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        $seen=$prompt['review_contract']['priority_checks']??[];
        return json_encode(['jobs'=>[$job]]);
    },allowDelivery:false);
$jobs=scope_runs(1,17,'initiative.prepare');
$child=end($jobs);
scope_check($verified['ok']&&($seen[0]['ref']??null)===$ref&&($seen[0]['role']??null)==='planning'
    &&(json_decode($child['goal'],true)['ob1_assessment_run_id']??null)===$plan,
    'The normal assessment consumed the worker directive and admitted a private follow-up');
$pdo->exec("UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP");
$issues=[];
$events=vp3_prod_sources_v1($pdo,$live,$scope,$grants,$epochs,time()-3600,time(),$issues);
$current=vp3_mgmt_reconcile_v1($history,$events,time(),true);
$report=vp3_mgmt_report_v1($current,$now-3600,time());
scope_check(!$issues&&$report['stats']['assigned']===1&&$report['stats']['recovered']===0&&$report['stats']['verified']===1
    &&!in_array('outcome',array_column($events,'kind'),true),'Only the native assignment receipt earns credit for assignment');
$pending=null;
foreach($events as $e)if(($e['run']??0)==$child['id']&&$e['kind']==='assignment')$pending=$e;
scope_check(vp3_mgmt_open_run_v1($pdo,$scope,$pending,time()),'Rechecks confirm an eligible queued assignment');
$pdo->exec("UPDATE agent_workflow_runs SET status='paused' WHERE id=".(int)$child['id']);
scope_check(!vp3_mgmt_open_run_v1($pdo,$scope,$pending,time()),'A pause after detection wins before corrective dispatch');
$pdo->exec("UPDATE agent_workflow_runs SET status='approved' WHERE id=".(int)$child['id']);
$done=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,(int)$child['id']),
    static fn()=>'{"draft":"Private test plan."}',allowDelivery:false);
$delivered=vp3_prod_sources_v1($pdo,$live,$scope,$grants,$epochs,time()-3600,time(),$issues);
$resolved=vp3_mgmt_reconcile_v1($current,$delivered,time(),true);
$impact=vp3_mgmt_report_v1($resolved,$now-3600,time())['stats'];
$trace=vp3_mgmt_trace_v1($resolved,array_column($delivered,null,'id'),$epochs,time());
$exact=array_column($trace['assignments'],null,'run')[$child['id']];
scope_check($exact['assessment']===$plan&&$exact['status']==='completed'&&$exact['output']==='draft'
    &&$exact['delivery']!=='posted'&&!str_contains(json_encode($trace),'Private test plan'),
    'Worker trace binds assessment, exact child and private output without disclosing contents');
scope_check($done['ok']&&$impact['assigned']===1&&$impact['results']===1&&$impact['discovery_seconds']>=7200,
    'A verified child result closes the discovery-to-result measurement exactly once');
$pdo->exec("UPDATE vp3_owner_decisions_v6 SET version_no=version_no+1,owner_priority='informational' WHERE decision_id='$offer'");
scope_check(!$hints($evidence),'A withdrawn priority cannot affect the next assessment');

// Verify the guard on a real saved private checkpoint. Advisory UI controls
// never cancel an active lease or suppress a report or another revision.
$guard=vp3_prod_id_v1($scope,'test-guard');
$loop['management']['guards'][$guard]=['role'=>'planning','action'=>'limit_retry','source'=>$assignment['source'],'until'=>time()+600];
$pdo->beginTransaction();
agent_brain_v122_upsert_system_memory($one,'initiative_sweep',VP3_LOOP_SUBJECT_V1,'Test.',$loop);
$reportJob=array_replace($job,['report'=>true]);
$other=array_replace($job,['primary'=>'calendar:event:701','refs'=>['calendar:event:701']]);
$multi=array_replace($job,['refs'=>[$ref,'calendar:event:701']]);
$batch=[$job,$other,$reportJob,$multi];
$gate=static fn($rev,$at)=>vp3_mgmt_gate_v1($pdo,$one,$scope,$epochs,$batch,[$ref=>$rev,'calendar:event:701'=>str_repeat('b',64)],$plan,$at);
scope_check($gate($revision,time())===[$other,$reportJob,$multi]&&$gate(str_repeat('b',64),time())===$batch
    &&$gate($revision,time()+601)===$batch,'Automatic repetition is bounded to a private task on one exact revision');
$gate($revision,time());
scope_check(count(vp3_loop_load_v1($pdo,$scope,$epochs)['management']['prevented'])===1,'Replaying a guard cannot inflate prevention totals');
$pdo->rollBack();
$origin='tasks';$peer=array_key_first(VP3_LOOP_LINKS_V1[$origin]);
$loop['roles'][$origin]['proof']='v1';
$source=vp3_prod_id_v1($scope,'revision',$origin,vp3_role_hash_v3([$scope,$origin,'v1']));
$loop['management']['guards'][$guard]=['role'=>$origin,'peer'=>$peer,'source'=>$source,'until'=>time()+600,'action'=>'break_cycle'];
$sent=$loop['roles'][$origin]['sent'];
vp3_loop_send_v1($loop,$origin,$peer,'finding','changed_source',time(),1,'echo');
scope_check($loop['roles'][$origin]['sent']===$sent&&count($loop['management']['prevented'])===1,'The worker actually suppresses a repeated edge');
$loop['roles'][$origin]['proof']='v2';
vp3_loop_send_v1($loop,$origin,$peer,'finding','changed_source',time(),1,'fresh');
scope_check($loop['roles'][$origin]['sent']===$sent+1,'Fresh evidence bypasses the circuit breaker');
$disabled=vp3_specialist_management_state_v1($pdo,$one);
vp3_specialist_management_update_v1($pdo,$one,'planning',$disabled['revision'],['enabled'=>false]);
$after=$read();
scope_check(!isset($after['management']['reviews']['planning'])&&!in_array($target,array_column($after['management']['timeline'],'target'),true)
    &&!isset(vp3_loop_load_v1($pdo,$scope,array_diff_key($epochs,['planning'=>true]))['management']),
    'Grant changes revoke dependent directions and history on the next read');
scope_check(scope_messages()===$before,'Management generated no Chat or notification work');
echo "OB1_MANAGEMENT=PASS\n";
