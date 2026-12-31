<?php
declare(strict_types=1);

// No configured application or outbound provider. Block both the actual save
// and the error receipt. Use the original job engine to expire and reclaim.
if(PHP_SAPI!=='cli'||getenv('VP3_IMAGE_TEST_DSN')||defined('STONEFELLOW_ROOT'))exit(64);
$mode=match($argv[1]??''){'--open'=>'open','--closed'=>'closed',default=>exit(64)};
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
if($mode==='closed')$pdo->exec("DELETE FROM agent_activity_state WHERE user_id=1");
$policy=vp3_initiative_policy_v1($one,17);
$scope=[1,17,170,$policy['revision']];
vp3_ddd_store_v10(1,static function(&$s)use($scope,$mode){
    vp3_ddd_begin_v10($s,$scope,'test-access','test-settings',$mode,45,time()-($mode==='closed'?305:2),900);
    $s['active']['expected']=['ob1'=>['state'=>'pending']];
},true);
$observe=static fn()=>vp3_ddd_store_v10(1,static fn(&$s)=>$s['active']);
$run=scope_make_plan($one,17,'Private assessment storage interruption');
$claim=scope_claim($one,$run);
$calls=$writes=0;
$pdo->sqliteCreateFunction('block_save',static function()use(&$writes){
    ++$writes;
    $e=new PDOException('Synthetic write conflict');
    $e->errorInfo=['HY000',1205,'fixture'];
    throw $e;
});
$pdo->exec("CREATE TRIGGER block_save BEFORE INSERT ON agent_workflow_receipts WHEN NEW.run_id=$run BEGIN SELECT block_save(); END");
$model=static function()use(&$calls,$pdo,$run,$observe,$claim){
    ++$calls;
    $row=array_values($observe()['dispatch']??[])[0]??[];
    scope_check(($row['stage']??null)==='start'&&$row['outcome']==='pending'&&$row['attempt']===1,
        'DDD sees one pending attempt before the provider');
    $intent=$pdo->query("SELECT metadata_json FROM agent_workflow_events WHERE event_type='model_intent' AND run_id=$run")->fetchColumn();
    scope_check(!$pdo->inTransaction()&&json_decode((string)$intent,true)===['operation'=>vp3_job_operation_v30(1,$run,(int)$claim['action']['id']),'attempt'=>1],
        'Committed intent precedes model request without a transaction or prompt');
    return '{"jobs":[]}';
};
try{vp3_initiative_execute_v1($pdo,$one,$claim,$model,allowDelivery:false);}
catch(PDOException $e){if(($e->errorInfo[1]??null)!==1205)throw $e;}
$pdo->exec('DROP TRIGGER block_save');
$window=$observe();
$event=array_values($window['dispatch']??[])[0]??[];
scope_check($calls===1&&$writes>=2&&($event['stage']??null)==='unresolved'&&$event['provider']==='returned'
    &&empty($event['confirmed'])&&vp3_ddd_reliability_v30($window,time())['unresolved']===1,
    'Two failed saves leave the completed mock response visible as unresolved, never confirmed');
$scopeAgain=vp3_initiative_execute_v1($pdo,$one,$claim,$model,allowDelivery:false);
scope_check($scopeAgain['reason']==='outcome_uncertain'&&$calls===1,'The same active lease cannot redispatch inference');
$pdo->exec("UPDATE agent_workflow_runs SET lease_expires_at='2001-01-01 00:00:00' WHERE id=$run");
scope_check(array_values($observe()['dispatch'])[0]['provider']==='returned','Denied replay retains the first response evidence');
$recovery=agent_job_recover_expired_v1900($pdo,$one,1,$run);
$pdo->exec("UPDATE agent_workflow_runs SET next_attempt_at='2001-01-01 00:00:00' WHERE id=$run");
$pdo->exec("UPDATE agent_workflow_actions SET available_at='2001-01-01 00:00:00' WHERE run_id=$run");
$row=agent_workflow_row_v1400($pdo,1,$run);
scope_check($recovery['failed']===1&&$row['last_error_class']==='outcome_uncertain'
    &&$row['status']==='failed'&&!agent_worker_cloud_active_row_v1910($pdo,$one,$claim),
    'Unknown provider outcome stays on hold and releases the expired lease');
scope_check(agent_job_claim_run_v1900($pdo,$one,$run,'cloud',agent_worker_cloud_worker_id_v1910(1))===null
    &&!(int)$pdo->query("SELECT count(*) FROM agent_workflow_receipts WHERE run_id=$run")->fetchColumn()&&$calls===1,
    'Backoff cannot convert uncertainty into another provider call or fabricated receipt');
$denied=false;
try{agent_job_retry_v1900($pdo,$one,$run);}catch(RuntimeException){$denied=true;}
scope_check($denied,'A generic retry cannot erase the hold');
$next=scope_make_plan($two,19,'Another owner can continue');
$second=scope_claim($two,$next);
$result=vp3_initiative_execute_v1($pdo,$two,$second,static fn()=>'{"jobs":[]}',allowDelivery:false);
scope_check($result['ok']&&!empty($result['receipt']['receipt_id']),'Other owner completes on the same worker');
echo "INITIATIVE_RELIABILITY_V30 $mode=PASS\n";
