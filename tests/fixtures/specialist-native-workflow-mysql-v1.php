<?php
declare(strict_types=1);

// Invoked by the disposable native MySQL specialist fixture after its policy
// races. These are production workflow tables and executors, with no SQL shim.
function column_exists(string $table,string $column): bool
{
    $q=db()->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    $q->execute([$table,$column]);return $q->fetchColumn()!==false;
}
function setting(string $key,mixed $fallback=''): mixed
{
    $q=db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$key]);
    $value=$q->fetchColumn();return $value===false?$fallback:$value;
}
$soulRoot=sys_get_temp_dir().'/vp3-specialist-native-workflows-'.bin2hex(random_bytes(6));
mkdir($soulRoot,0700,true);define('STONEFELLOW_ROOT',$soulRoot);
register_shutdown_function(static function()use($soulRoot):void{
    if(!is_dir($soulRoot))return;
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($soulRoot,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file){if($file->isDir()&&!$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());}
    rmdir($soulRoot);
});
require_once dirname(__DIR__,2).'/includes/agent-job-engine-v1900.php';
require_once dirname(__DIR__,2).'/includes/agent-worker-cloud-v1910.php';
agent_job_engine_ensure_schema_v1900($pdo);agent_work_dependencies_ensure_schema_v174($pdo);
$user=$pdo->query('SELECT * FROM users WHERE id=2')->fetch();
function sm_workflow_priority(string $source): array
{
    return ['key'=>'specialist-fixture-'.bin2hex(random_bytes(6)),'title'=>'Private review','source'=>$source,
        'prompt'=>'Review the authorized private fixture.','risk_level'=>'low','requires_approval'=>false];
}
function sm_workflow_reject(callable $work,string $label): void
{
    try{$work();}catch(Vp3SpecialistUnavailableV1 $error){sm_mysql_check(true,$label);return;}
    throw new RuntimeException('Expected management denial: '.$label);
}
sm_mysql_edit(2,'planning',['enabled'=>false]);
sm_workflow_reject(static fn()=>agent_job_enqueue_from_brain_v1900($pdo,$user,sm_workflow_priority('calendar_upcoming')),
    'disabled Planning rejects actual native workflow creation before a job becomes visible');
sm_mysql_check((int)$pdo->query('SELECT COUNT(*) FROM agent_workflow_runs')->fetchColumn()===0,
    'denied native Planning admission rolls back the complete workflow');
sm_mysql_edit(2,'planning',['enabled'=>true]);
$job=agent_job_enqueue_from_brain_v1900($pdo,$user,sm_workflow_priority('calendar_upcoming'));
$id=(int)$job['id'];
sm_mysql_check((int)$pdo->query("SELECT COUNT(*) FROM agent_specialist_management_jobs_v1 WHERE source_kind='distributed' AND source_key='".$id."'")->fetchColumn()===1,
    'actual native Planning workflow creation stores its immutable assignment stamp atomically');
sm_mysql_edit(2,'planning',['enabled'=>false]);sm_mysql_edit(2,'planning',['enabled'=>true]);
sm_mysql_check(agent_job_claim_run_v1900($pdo,$user,$id,'cloud','fixture')===null
    &&agent_workflow_row_v1400($pdo,2,$id)['status']==='failed',
    'actual native claimant terminally rejects a queued Planning job after disable and re-enable');
$job=agent_job_enqueue_from_brain_v1900($pdo,$user,sm_workflow_priority('calendar_upcoming'));
$id=(int)$job['id'];$claim=agent_job_claim_run_v1900($pdo,$user,$id,'cloud','fixture');
sm_mysql_check(is_array($claim),'a fresh authorized Planning workflow obtains its normal native lease');
sm_mysql_edit(2,'planning',['enabled'=>false]);
$result=agent_job_record_result_v1900($pdo,$user,$id,(int)$claim['action']['id'],$claim['lease_token'],'late-result',true,'Must not publish',['prepared_instruction'=>'PRIVATE_LATE_PAYLOAD']);
$receipt=$pdo->query('SELECT status,error_class,result_json FROM agent_workflow_receipts WHERE id='.(int)$result['receipt_id'])->fetch();
sm_mysql_check($result['run']['status']==='failed'&&$receipt['status']==='failed'&&$receipt['error_class']==='specialist_unavailable'
    &&!str_contains((string)$receipt['result_json'],'PRIVATE_LATE_PAYLOAD'),
    'native result commit rejects and discards a successful late payload after Planning disable');
sm_mysql_edit(2,'planning',['enabled'=>true]);
$job=agent_job_enqueue_from_brain_v1900($pdo,$user,sm_workflow_priority('calendar_upcoming'));
$result=agent_worker_cloud_execute_once_v1910($pdo,$user);
sm_mysql_check($result['ok']&&$result['reason']==='completed'
    &&agent_workflow_row_v1400($pdo,2,(int)$job['id'])['status']==='completed',
    'the actual Cloud worker completes fresh authorized Planning orchestration');

$pdo->exec("INSERT INTO package_entitlements VALUES(1,'specialist.commerce.access',1,NULL,NULL)");
sm_workflow_reject(static fn()=>agent_job_enqueue_from_brain_v1900($pdo,$user,sm_workflow_priority('commerce')),
    'package eligibility alone cannot start native Commerce while the owner selection is off');
sm_mysql_edit(2,'commerce',['enabled'=>true,'activity_mode'=>'on_request']);
sm_workflow_reject(static fn()=>agent_job_enqueue_from_brain_v1900($pdo,$user,sm_workflow_priority('commerce')),
    'on-request Commerce cannot enter the autonomous native job queue');
sm_mysql_edit(2,'commerce',['activity_mode'=>'proactive']);
$job=agent_job_enqueue_from_brain_v1900($pdo,$user,sm_workflow_priority('commerce'));
$id=(int)$job['id'];
$pdo->exec("UPDATE package_entitlements SET is_enabled=0 WHERE capability_key='specialist.commerce.access'");
sm_mysql_check(agent_job_claim_run_v1900($pdo,$user,$id,'cloud','fixture')===null
    &&agent_workflow_row_v1400($pdo,2,$id)['status']==='failed',
    'Commerce package revocation stops its actual queued worker before execution');
$pdo->exec("UPDATE package_entitlements SET is_enabled=1 WHERE capability_key='specialist.commerce.access'");
$job=agent_job_enqueue_from_brain_v1900($pdo,$user,sm_workflow_priority('commerce'));
$result=agent_worker_cloud_execute_once_v1910($pdo,$user);
sm_mysql_check($result['ok']&&$result['reason']==='completed'
    &&agent_workflow_row_v1400($pdo,2,(int)$job['id'])['status']==='completed',
    'the actual Cloud worker completes a fresh authorized Commerce orchestration');
echo 'SPECIALIST_NATIVE_WORKFLOW_MYSQL_V1=PASS'.PHP_EOL;
