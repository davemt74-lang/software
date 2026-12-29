<?php
declare(strict_types=1);

// Isolated native workflow fixture. No subscription, API, model or network request.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-ddd-metrics-v10.php';
require_once dirname(__DIR__).'/includes/main-feed-push-schema-v1.php';

[$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($pdo,$one,$binding);
$start=time()-120;$end=$start+240;
$read=static function(int $a,int $b,?array $policy=null)use($pdo,$one,$binding){
    $pdo->exec('PRAGMA query_only=ON');
    try{return vp3_ddd_metrics_v10($pdo,$one,$policy??$binding,$a,$b);}
    finally{$pdo->exec('PRAGMA query_only=OFF');}
};
$missing=$read($start,$end);
scope_check(count($missing['roles'])===29&&$missing['partial']&&$missing['totals']['tokens']===null
    &&$missing['totals']['push_attempted']===null&&$missing['totals']['handoffs']===null,'Missing evidence remains unknown for all 29 roles');
foreach([['revision'=>str_repeat('f',32)],['conversation_id'=>171],['owner_user_id'=>2],['agent_id'=>18]] as $change){
    try{$read($start,$end,$change+$binding);throw new LogicException('Accepted a different binding');}
    catch(RuntimeException $e){scope_check(in_array($e->getCode(),[403,404],true),'Changed binding fails closed');}
}
foreach([[$end,$end],[$end,$start],[$start,$start+86401]] as [$a,$b]){
    try{$read($a,$b);throw new LogicException('Invalid bounds accepted');}
    catch(InvalidArgumentException $e){scope_check($e->getCode()===422,'Rejected invalid measurement interval');}
}

vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$plan=(int)end($plans)['id'];
$verified=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$plan),static fn($p)=>'{"jobs":[]}',allowDelivery:false);
scope_check($verified['ok']&&count($epochs)===29,'Actual OB1 planner transaction includes every eligible specialist');
$pdo->exec("UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP;
    UPDATE agent_workflow_receipts SET created_at=CURRENT_TIMESTAMP");
$pass=vp3_agent_loop_pass_v1($pdo,$one,$binding,time(),'timer');
$loop=vp3_loop_load_v1($pdo,$scope,$epochs);
scope_check($pass['state']==='complete'&&count($loop['roles'])===29,'Durable worker checkpoint includes the entire team');
$at=$start+40;$wall=static fn($epoch)=>gmdate('Y-m-d H:i:s',$epoch);
$secret='SECRET-NOT-IN-REPORT';
$source=['task:1'=>str_repeat('b',64)];
$goal=['binding'=>$binding,'sources'=>$source,'primary'=>'task:1','tool'=>'work.prepare_private','focus'=>$secret,
    'report'=>true,'ob1_assessment_run_id'=>$plan];
scope_check(vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256','ddd-metrics'),$child),'Admitted native Tasks job');
$action=(int)$pdo->query("SELECT id FROM agent_workflow_actions WHERE run_id=$child")->fetchColumn();
$addMessage=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES(170,?,?,?,?)");
$addMessage->execute([null,'assistant',$secret,$wall($at)]);$message=(int)$pdo->lastInsertId();
$addMessage->execute([1,'user',$secret,$wall($at+1)]);$reply=(int)$pdo->lastInsertId();
$result=json_encode(['effect_state'=>'private_draft_ready','initiative_draft'=>$secret,'initiative_delivery'=>'delivered',
    'initiative_message_id'=>$message]);
$pdo->prepare("UPDATE agent_workflow_runs SET status='completed',created_at=?,started_at=?,updated_at=?,attempt_count=2 WHERE id=?")
    ->execute([$wall($at-12),$wall($at-7),$wall($at),$child]);
$pdo->prepare("UPDATE agent_workflow_actions SET status='completed',result_json=?,attempt_count=2 WHERE id=?")->execute([$result,$action]);
$receipt=$pdo->prepare("INSERT INTO agent_workflow_receipts(run_id,owner_user_id,action_id,executor,attempt_no,status,created_at,receipt_key,result_json)
    VALUES(?,1,?,'cloud',?,?,?,?,?)");
$receipt->execute([$child,$action,1,'retry_scheduled',$wall($at-5),hash('sha256','retry'),'{}']);
$receipt->execute([$child,$action,2,'completed',$wall($at),hash('sha256','done'),$result]);
$owner=$pdo->prepare("INSERT INTO agent_workflow_events(run_id,owner_user_id,event_type,actor_kind,created_at,metadata_json)
    VALUES(?,1,'initiative_owner_decision','owner',?,?)");
for($i=0;$i<2;$i++)$owner->execute([$child,$wall($at+1),json_encode(['message_id'=>$message,'reply_message_id'=>$reply])]);
$key=vp3_owner_record_v6($pdo,$scope,'tasks','work',str_repeat('e',64),'topic',$epochs['tasks'],'work','high',
    $at,$end+3600,$child,sources:$source,primary:'task:1');
$pdo->exec("UPDATE vp3_owner_decisions_v6 SET version_no=2,message_id=$message WHERE decision_id='$key';
    INSERT INTO vp3_owner_feedback_v6 VALUES('$key',2,'useful',$at,0)");
$pdo->exec("CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
    run_id INTEGER,specialist_key TEXT,service_key TEXT,service_job_key TEXT,source TEXT,service_status TEXT,usage_known INTEGER,
    total_tokens INTEGER,cost_currency TEXT,estimated_cost_micros INTEGER,latency_ms INTEGER,created_at TEXT)");
$ledger=$pdo->prepare("INSERT INTO ai_execution_ledger(user_id,agent_id,conversation_id,run_id,specialist_key,service_key,service_job_key,
    source,service_status,usage_known,total_tokens,cost_currency,estimated_cost_micros,latency_ms,created_at)
    VALUES(?,?,?,?,?,'initiative',?,'vp3_cloud','completed',1,200,'USD',500,51,?)");
foreach([[1,17,170,$child,'tasks'],[2,17,170,$child,'tasks'],[1,17,171,$child,'tasks'],[1,17,170,$child,'planning'],
    [1,18,170,$child,'tasks'],[1,17,170,99999,'tasks']] as $line)$ledger->execute([...$line,hash('sha256','run:'.$line[3]),$wall($at)]);
vp3_main_push_install_v1($pdo);
$pdo->exec("INSERT INTO vp3_main_push_v1(installation,owner_user_id,session_hash,owner_hash,endpoint_hash,key_id,
    subscription_cipher,agent_id,conversation_id,cursor_id,updated_at) VALUES('a',1,'s','o','e','k','x',17,170,0,$at);
    INSERT INTO vp3_main_pending_v2 VALUES('a','agent_post','$message',$at);
    INSERT INTO vp3_main_receipts_v2(event_ref,installation,category,post_epoch,attempt_epoch,accepted_epoch,observed_epoch,outcome,message_id)
    VALUES('abc','a','agent_post',$at,$at,$at,$at,'shown',$message),('def','a','test',$at,$at,$at,$at,'shown',$message)");
$pdo->exec("UPDATE agent_workflow_events SET to_status='stale' WHERE event_type='initiative_owner_decision' AND run_id=$child");
$before=$pdo->query('SELECT total_changes()')->fetchColumn();
$data=$read($start,$end);$team=$data['totals'];$tasks=$data['roles']['tasks'];
scope_check(!$data['partial'],'All scoped sources available'.($data['issues']?' · '.implode(',',$data['issues']):''));
foreach($data['roles'] as $role=>$row){
    scope_check($row['ready_checks']+$row['queue_only']+$row['unconfigured']+$row['limited']===$row['inspections']
        &&$row['plan_started']+$row['prepare_started']===$row['started']
        &&$row['changed_handoffs']+$row['unchanged_handoffs']+$row['partial_handoffs']<=$row['resolved'],
        "Scoped inspection, execution and handoff totals reconcile for $role");
}
scope_check($team['reviews']===29&&min(array_column($data['roles'],'reviews'))===1&&$team['inspections']>=28
    &&$team['acknowledgments']>=28,'One decision per role with actual inspections and separate OB1 acknowledgments');
scope_check($tasks['posted']===1&&$tasks['replies']===1&&$tasks['stale_replies']===1&&$tasks['feedback']===1&&$tasks['responses']===2,
    'One post across two projections, one reply despite repeated events and one explicit feedback action');
scope_check($tasks['completed']===1&&$tasks['retries']===1&&$tasks['started']===1&&$tasks['pickup_seconds']==5,
    'Receipt outcomes and actual first pickup time remain distinct');
scope_check($tasks['p95_pickup_seconds']===5&&$tasks['pickup_samples']===1
    &&$data['roles']['ob1']['fresh_at']===null,'Pickup includes sample count. OB1 reviews stay distinct from specialist reads');
scope_check($data['routing']['routed']>0&&count($data['routing']['trail'])<=12
    &&!preg_match('/[a-f0-9]{32}|site_proof|site_key|authority/',json_encode($data['routing'])),
    'Anonymous decisions include no source identities');
scope_check($team['tokens']===200&&$tasks['calls']===1&&$tasks['latency_ms']==51&&$tasks['cost_micros']===500
    &&$tasks['tokens_per_result']==200&&$data['roles']['ob1']['tokens']===null,'Only authorized and correctly attributed usage counts');
scope_check($tasks['push_queued']===1&&$tasks['push_attempted']===1&&$tasks['push_accepted']===1&&$tasks['push_displayed']===1
    &&$tasks['push_opened']===0,'Verified browser attempts, acceptance, display and open are separate from subscription tests');
scope_check($read($start,$end)===$data&&$before===$pdo->query('SELECT total_changes()')->fetchColumn()
    &&!str_contains(json_encode($data),$secret),'Repeated reads are identical, contain no private data and perform zero writes');
scope_check($tasks['proactive']===1&&$tasks['requested']===0&&$tasks['outputs']===1
    &&$tasks['positive']===1&&$tasks['useful']===1&&$tasks['prior_feedback']===0
    &&$data['roles']['ob1']['outputs']===0,'One automatic post, one useful decision and no draft credit for planner completion');
scope_check($team['validated']===0&&$team['no_assignment']===29&&count(array_filter(array_column($data['roles'],'review')))===29,
    'Receipt reads without model decisions remain unvalidated for every role');
$pdo->exec('SAVEPOINT ledger_window');
$pdo->prepare("UPDATE ai_execution_ledger SET created_at=?,total_tokens=1000 WHERE id=1")->execute([$wall($start-30)]);
$outside=$read($start,$end)['roles']['tasks'];
scope_check($outside['calls']===0&&$outside['result_tokens']===1000&&$outside['tokens_per_result']==1000,
    'Pre-window work follows the exact completed job, independently of interval spend');
$pdo->prepare("UPDATE agent_workflow_receipts SET created_at=? WHERE run_id=? AND status='completed'")->execute([$wall($end+1),$plan]);
$ledger->execute([1,17,170,$plan,'ob1',hash('sha256','run:'.$plan),$wall($at)]);
$pdo->exec("UPDATE ai_execution_ledger SET total_tokens=9000 WHERE run_id=$plan");
$cross=$read($start,$end);
scope_check($cross['totals']['tokens']===9000&&$cross['totals']['result_tokens']===1000&&$cross['totals']['calls']===1,
    'Shared planner charged once and leaves result window open until it completes');
$pdo->exec("UPDATE ai_execution_ledger SET usage_known=0 WHERE id=1");
scope_check($read($start,$end)['roles']['tasks']['result_tokens']===null,'Unknown prior cost stays unknown');
$pdo->exec('ROLLBACK TO ledger_window; RELEASE ledger_window');
$pdo->exec('SAVEPOINT requested');
$stored=json_decode($pdo->query("SELECT goal FROM agent_workflow_runs WHERE id=$child")->fetchColumn(),true);
foreach(['owner_canvas_start','followthrough','followup','owner_continuation'] as $marker){
    $pdo->prepare("UPDATE agent_workflow_runs SET goal=? WHERE id=?")->execute([json_encode([$marker=>['id'=>2]]+$stored),$child]);
    $requested=$read($start,$end)['roles']['tasks'];
    scope_check($requested['requested']===1&&$requested['posted']===1&&$requested['proactive']===0,
        "Server origin $marker excludes a requested post from initiative counts");
}
$pdo->exec('ROLLBACK TO requested; RELEASE requested');
$pdo->exec('SAVEPOINT outcomes');
$pdo->exec("UPDATE vp3_owner_decisions_v6 SET version_no=10,created_epoch=$start-5 WHERE decision_id='$key'");
$addFeedback=$pdo->prepare('INSERT INTO vp3_owner_feedback_v6 VALUES(?,?,?,?,0)');
foreach(['accept','performed','decline','unhelpful','snooze','correct','dismiss','seen','useful'] as $i=>$feedback)
    $addFeedback->execute([$key,$i+3,$feedback,$at+2]);
$outcomes=$read($start,$end)['roles']['tasks'];
scope_check($outcomes['feedback']===8&&$outcomes['prior_feedback']===8&&$outcomes['positive']===1
    &&$outcomes['useful']===1&&$outcomes['accepted']===1&&$outcomes['performed']===1&&$outcomes['declined']===1
    &&$outcomes['corrected']===1&&$outcomes['snoozed']===1&&$outcomes['dismissed']===1&&$outcomes['unhelpful']===1,
    'Eight explicit older-work responses, one positive decision, no credit for views or a future version');
$pdo->exec('ROLLBACK TO outcomes; RELEASE outcomes');
$pdo->exec('SAVEPOINT native');
$addMessage->execute([null,'assistant',$secret,$wall($at+1)]);$native=(int)$pdo->lastInsertId();
$addMessage->execute([null,'assistant',$secret,$wall($at+2)]);$unlinked=(int)$pdo->lastInsertId();
$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode(['specialist'=>'operator']),$unlinked]);
$insertNative=$pdo->prepare("INSERT INTO vp3_specialist_events_v1
    (owner_id,agent_id,chat_id,policy_revision,specialist,kind,source_key,dedupe,state,created_epoch,message_id)
    VALUES(1,17,170,?,'operator','voicemail',?,?,'posted',?,?)");
$insertNative->execute([$scope[3],$secret,hash('sha256','native'),$at,$native]);
$insertNative->execute([str_repeat('d',32),$secret,hash('sha256','bad-feed'),$at,$unlinked]);
$sample=$read($start,$end);
scope_check($sample['roles']['operator']['native']===1&&$sample['totals']['posted']===$team['posted']+1
    &&$sample['unlinked_assistant']===$data['unlinked_assistant']+1&&!str_contains(json_encode($sample),$secret),
    'Native event recovers an independently verified message. A context label and another binding never count');
vp3_role_record_v3($pdo,$scope,'operator','event','same-post',vp3_role_hash_v3($scope),hash('sha256','native'),
    'delivered',1,$at,$at,$end+5000,0,$native);
scope_check($read($start,$end)['roles']['operator']['native']===1,'Native and journal links to a single post remain deduplicated');
$pdo->exec('ROLLBACK TO native; RELEASE native');
$pdo->exec('SAVEPOINT attention');
$report=vp3_role_record_v3($pdo,$scope,'commerce','report','report-item',$epochs['commerce'],hash('sha256','report'),
    'verified',1,$at,$at,$end+3600,$plan);
vp3_role_accept_v3($pdo,$scope,[$report],'ob1',$at+1,$plan);
$decision=vp3_owner_record_v6($pdo,$scope,'commerce','report',$report,'new-topic',$epochs['commerce'],'buyer_followup',
    'normal',$at+1,$end+3600,$plan);
$pdo->prepare("INSERT INTO vp3_report_attention_v8 VALUES(?,'held','quiet',?,0,0,0,0)")->execute([$decision,$at+2]);
$quiet=$read($start,$end)['roles']['commerce'];
scope_check($quiet['held_decisions']===1&&$quiet['held']===0&&$quiet['hold_reasons']===['quiet'=>1]
    &&$quiet['findings']>0,'A deferred Commerce report identifies quiet hours independently of pending drafts');
scope_check($read($start,$at+2)['roles']['commerce']['held_decisions']===0,'A later hold cannot rewrite an earlier window');
// Delayed result reads preserve a verified hold at the exclusive cutoff.
require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
$history=['id'=>bin2hex(random_bytes(12)),'start'=>$start,'end'=>$end,
    'chat'=>170,'agent'=>17,'revision'=>$scope[3],'outcome'=>'complete'];
vp3_ddd_store_v10(1,static function(&$state)use($history){$state=['active'=>$history];},true);
vp3_ddd_prior_hold_v14($scope,$decision,['reviewed_epoch'=>$at+2,'disposition'=>'held']);
$history=vp3_ddd_store_v10(1,static fn(&$state)=>$state['active']);
$pdo->exec('SAVEPOINT after_end');
$pdo->prepare("UPDATE vp3_report_attention_v8 SET disposition='private',reviewed_epoch=? WHERE decision_id=?")->execute([$end+1,$decision]);
$historical=vp3_ddd_metrics_v10($pdo,$one,$binding,$start,$end,$history);
scope_check($historical['roles']['commerce']['held_decisions']===1&&
    !str_contains(json_encode($historical),$decision),'A post-cutoff replacement preserves only the authorized pre-cutoff disposition');
$pdo->exec('ROLLBACK TO after_end; RELEASE after_end');
vp3_ddd_store_v10(1,static function(&$state){$state=[];});
$pdo->prepare("UPDATE vp3_report_attention_v8 SET basis=? WHERE decision_id=?")->execute([$secret,$decision]);
$sample=$read($start,$end);
scope_check(!str_contains(json_encode($sample),$secret)&&$sample['roles']['commerce']['hold_reasons']===['other_hold'=>1],
    'A nonstandard hold cannot expose private text');
$pdo->prepare("UPDATE vp3_report_attention_v8 SET disposition='pending',basis='composing' WHERE decision_id=?")->execute([$decision]);
$pdo->prepare("INSERT INTO vp3_specialist_events_v1
    (owner_id,agent_id,chat_id,policy_revision,specialist,kind,source_key,dedupe,state,created_epoch,checked_epoch,next_epoch)
    VALUES(1,17,170,?,'commerce','report_decision',?,?,'pending',?,?,?)")
    ->execute([$scope[3],$report,hash('sha256','pending-check'),$at,$at+4,$at+64]);
$deferred=$read($at+3,$end)['roles']['commerce'];
scope_check($deferred['held_decisions']===1&&$deferred['hold_reasons']===['composing'=>1]&&$deferred['next_hold_check']===$at+64,
    'A pending deadline held by a busy Chat uses the checked event time and exact recorded retry');
$pdo->exec('ROLLBACK TO attention; RELEASE attention');
$left=$read($start,$at);$right=$read($at,$end);
foreach(['posted','replies','completed','reviews','events','responses','received','resolved','handoffs','calls','push_accepted'] as $field)
    scope_check($left['totals'][$field]+$right['totals'][$field]===$team[$field],"Half-open windows partition $field exactly");
// Historical failed attempts keep their original machine-readable codes
// even if the next attempt succeeds. No provider text is evidence.
$pdo->exec('SAVEPOINT diagnostic');
$diagnostics=[
    ['initiative_unconfirmed',['failure_cause'=>'storage_error','failure_phase'=>'commit','storage_diagnostic'=>[
        'code'=>'storage_contention','stage'=>'commit','reference'=>'2d463e28d296','sqlstate'=>'40001','database_code'=>1213]],'storage_contention'],
    ['source_unavailable',['failure_cause'=>'source_unavailable'],'source_unverified'],
    ['assessment_sources_changed',['failure_cause'=>'source_changed','change_kind'=>'superseded'],'source_changed'],
    ['initiative_unconfirmed',['failure_cause'=>'source_changed'],'source_changed'],
    ['assessment_unverified',['failure_cause'=>'unconfirmed','message'=>'source_unavailable storage_contention'],null],
    ['initiative_unconfirmed',['failure_cause'=>'storage_error','storage_diagnostic'=>['code'=>'storage_contention']],null],
];
$update=$pdo->prepare("UPDATE agent_workflow_receipts SET error_class=?,result_json=? WHERE action_id=? AND attempt_no=1");
foreach($diagnostics as $n=>[$code,$proof,$reason]){
    $update->execute([$code,json_encode($proof),$action]);
    $sample=$read($start,$end);
    $found=array_filter(array_intersect_key($sample['totals'],array_flip(['storage_contention','source_changed','source_unverified'])));
    scope_check($found===($reason?[$reason=>1]:[])&&$sample['totals']['events']===$team['events']
        &&$sample['roles']['tasks']['retries']===1&&(!$reason||$sample['roles']['tasks'][$reason]===1)
        &&!str_contains(json_encode($sample),'2d463e28d296'),"Diagnostic case $n counts exact codes without extra events or private details");
}
$pdo->exec("UPDATE agent_workflow_runs SET status='failed' WHERE id=$child;
    UPDATE agent_workflow_actions SET status='failed' WHERE id=$action;
    UPDATE agent_workflow_receipts SET status='failed',error_class='source_unavailable',result_json='{}'
        WHERE action_id=$action AND attempt_no=2");
$failure=$read($start,$end)['roles']['tasks'];
scope_check($failure['failed']===1&&$failure['source_unverified']===1&&$failure['success_pct']==0,
    'Terminal receipt includes the same diagnostic breakdown as retry receipts');
$pdo->exec('ROLLBACK TO diagnostic; RELEASE diagnostic');
// Delayed delivery updates the receipt, while the run itself can be old.
// The same message must survive the loss of the owner decision projection.
$pdo->exec('SAVEPOINT late');
$pdo->exec("DELETE FROM vp3_owner_decisions_v6 WHERE decision_id='$key';
    DELETE FROM agent_workflow_events WHERE run_id=$child;
    UPDATE agent_workflow_runs SET created_at=datetime('now','-2 hours'),updated_at=datetime('now','-2 hours'),
        started_at=datetime('now','-2 hours') WHERE id=$child;
    UPDATE agent_workflow_receipts SET created_at=datetime('now','-2 hours') WHERE run_id=$child");
$pdo->prepare("INSERT INTO agent_workflow_events(run_id,owner_user_id,event_type,actor_kind,created_at,metadata_json)
    VALUES(?,1,'initiative_reported','system',?,?)")->execute([$child,$wall($at),json_encode(['message_id'=>$message])]);
$late=$read($start,$end)['roles']['tasks'];
scope_check($late['posted']===1&&$late['completed']===0&&$late['started']===0,'Delayed posts retain attribution without replaying old work');
$pdo->exec('ROLLBACK TO late; RELEASE late');
foreach(['private','withheld','pending'] as $delivery){
    $pdo->exec('SAVEPOINT hold');
    $held=json_encode(['effect_state'=>'private_draft_ready','initiative_draft'=>$secret,'initiative_delivery'=>$delivery]);
    $pdo->prepare("UPDATE agent_workflow_actions SET result_json=? WHERE id=?")->execute([$held,$action]);
    $pdo->prepare("UPDATE agent_workflow_receipts SET result_json=? WHERE action_id=? AND status='completed'")->execute([$held,$action]);
    $pdo->exec("DELETE FROM vp3_owner_decisions_v6 WHERE decision_id='$key'");
    $silent=$read($start,$end)['roles']['tasks'];
    scope_check($silent['held']===(int)($delivery!=='private')&&$silent['private']===(int)($delivery==='private')
        &&$silent['posted']===0&&$silent['push_accepted']===0&&$silent['completed']===1,"$delivery completion is never a posted result");
    $pdo->exec('ROLLBACK TO hold; RELEASE hold');
}
$pdo->exec('SAVEPOINT capacity');
$pdo->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<513)
    INSERT INTO agent_workflow_events(run_id,owner_user_id,event_type,actor_kind,created_at,metadata_json)
    SELECT $child,1,'initiative_owner_decision','owner',CURRENT_TIMESTAMP,'{}' FROM n");
$capped=$read($start,$end);
scope_check($capped['partial']&&in_array('reply_limit',$capped['issues'],true),'Overflow reports a bounded partial reading');
$pdo->exec('ROLLBACK TO capacity; RELEASE capacity');
$pdo->exec('SAVEPOINT unmeasured');
$pdo->exec("UPDATE ai_execution_ledger SET usage_known=0 WHERE id=1;UPDATE agent_workflow_actions SET result_json='{}' WHERE id=$action");
$changed=$read($start,$end);
scope_check($changed['partial']&&in_array('receipt_unverified',$changed['issues'],true)&&$changed['roles']['tasks']['completed']===0
    &&$changed['totals']['tokens']===null,'An unmatched receipt and unmeasured AI call cannot be credited');
$pdo->exec('ROLLBACK TO unmeasured; RELEASE unmeasured');
$policy=vp3_specialist_management_state_v1($pdo,$one);
vp3_specialist_management_update_v1($pdo,$one,'tasks',$policy['revision'],['activity_mode'=>'on_request']);
$grant=vp3_specialist_cycle_access_v1($pdo,$one,false)['tasks'];
$manual=['owner_continuation'=>['id'=>3]]+$stored;
$manual['_specialist_management']=vp3_specialist_runtime_stamp_v1($grant);
$manual['_role_guard_v3']=vp3_role_guard_v3($one,$manual,'initiative.prepare');
$pdo->prepare('UPDATE agent_workflow_runs SET goal=? WHERE id=?')->execute([json_encode($manual),$child]);
$oneOff=$read($start,$end)['roles']['tasks'];
scope_check(!$oneOff['eligible']&&$oneOff['requested_receipts']===1&&$oneOff['proactive']===null,'Current manual receipt gives no background credit');
unset($manual['owner_continuation']);
$pdo->prepare('UPDATE agent_workflow_runs SET goal=? WHERE id=?')->execute([json_encode($manual),$child]);
scope_check($read($start,$end)['roles']['tasks']['requested_receipts']===0,'Background work cannot be counted as requested');
$policy=vp3_specialist_management_state_v1($pdo,$one);
vp3_specialist_management_update_v1($pdo,$one,'tasks',$policy['revision'],['enabled'=>false]);
$revoked=$read($start,$end);
scope_check(!$revoked['roles']['tasks']['eligible']&&$revoked['roles']['tasks']['events']===null
    &&$revoked['totals']['posted']===0&&$revoked['totals']['calls']===0,'Revocation hides historical activity and removes it from totals');
scope_check($revoked['roles']['tasks']['availability']==='disabled'&&$revoked['roles']['tasks']['hold_reasons']===null
    &&$revoked['roles']['tasks']['observation']===null&&$revoked['roles']['tasks']['positive']===null,
    'An ineligible role explains its availability without exposing historical reasons');
echo "PASS interval metrics, $checks checks across all 29 roles.\n";
