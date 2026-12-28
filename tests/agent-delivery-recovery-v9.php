<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_PHASE4_FIXTURE',true);
require __DIR__.'/specialist-obligations-v8.php';
require_once dirname(__DIR__).'/includes/agent-delivery-recovery-v9.php';
require_once dirname(__DIR__).'/includes/agent-discovery-schema-v1.php';
vp3_discovery_install_v1($pdo);
$closed=in_array('--closed',$argv,true);
if($closed)$pdo->exec('DELETE FROM agent_activity_state');
vp3_agent_memory_scope_set_current_v410(1,17);
$seed=static function(int $i,int $deadline=0,bool $ready=false)use($pdo,$one,$binding,$ev):int{
    $ref='calendar:event:1';
    $goal=['binding'=>$binding,'primary'=>$ref,'focus'=>'Deliver a verified result.',
        'sources'=>[$ref=>$ready?$ev[$ref]['revision']:hash('sha256',"obsolete-$i")],'report'=>true];
    if(!vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256',"test-$i"),$run,deadline:$deadline))
        throw new RuntimeException('Missing pending work');
    $claim=scope_claim($one,$run);
    $result=['initiative_delivery'=>'pending','effect_state'=>'private_draft_ready',
        'initiative_draft'=>$ready?'A valid independent calendar report.':'Do not publish stale reports.'];
    agent_worker_cloud_result_v1910($pdo,$one,$claim,true,'Pending review',$result);
    return $run;
};
$visit=static fn()=>$closed?vp3_initiative_delivery_sweep_v1($pdo,4):vp3_initiative_deliver_pending_v1($pdo,$one,17);
for($i=0;$i<8;++$i)$seed($i);
$valid=$seed(9,0,true);
$pending=static fn()=>vp3_initiative_pending_results_v1($pdo,1,['id'=>17],true);
scope_check(count($pending())===9&&(int)$pending()[8]['run_id']===$valid,'Ninth candidate starts beyond the old window');
scope_check($visit()&&count(scope_messages())===1&&scope_messages()[0]['message']==='A valid independent calendar report.',
    'Ready item reaches the correct conversation in one visit despite two blocked batches');
scope_check(!$visit()&&!$pending()&&count(scope_messages())===1,'No replay or duplicate action');
$far=$seed(10,time()+2400);
$near=$seed(11,time()+180);
scope_check(array_map('intval',array_column($pending(),'run_id'))===[$near,$far],'Nearest live deadline first');
[$queued,$run]=request_work(false,'Review the next task.','task:1002','tasks.read');
scope_check($queued&&$run>0,'Task admitted');
prepare_work_v8($run,'CONFIDENTIAL');
request_work(true,'Review the next task.','task:1002','tasks.read');
scope_check($visit()&&count(scope_messages())===2&&!str_contains(json_encode(scope_messages()),'CONFIDENTIAL'),
    'A stale saved result does not block an independent authorized obligation');
$now=time();
$scopes=static fn()=>vp3_recovery_scopes_v9($pdo,4,time());
$trial=['created'=>$now,'expires'=>$now+1200,'id'=>'trial','education'=>['family'=>'education'],'basis'=>[['from'=>'education']],
    'activity'=>['kind'=>'story','choices'=>['A','B']]];
$write=static function(array $body)use($pdo,$binding):void{
    $pdo->prepare('INSERT OR REPLACE INTO agent_discovery_v1 VALUES (1,17,170,?,1,?)')
        ->execute([$binding['revision'],json_encode($body,JSON_THROW_ON_ERROR)]);
};
$write(['paused'=>true,'trial'=>$trial]);
scope_check(!$scopes(),'Paused learning is never admitted');
$write(['trial'=>['expires'=>$now-1]+$trial]);
scope_check(!$scopes(),'Expired learning is never admitted');
$write(['trial'=>$trial]);
scope_check(count($scopes())===1&&(int)$scopes()[0]['agent_id']===17,'Learning can wake an independent delivery visit without pending work');
si_edit('education',['enabled'=>false]);
scope_check(!vp3_initiative_delivery_sweep_v1($pdo,1),'Scheduling cannot override a disabled specialist');
si_edit('education',['enabled'=>true,'activity_mode'=>'proactive']);
scope_check(vp3_initiative_delivery_sweep_v1($pdo,1)===1&&vp3_initiative_delivery_sweep_v1($pdo,1)===0
    &&(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE conversation_id=170 AND context_json LIKE '%agent_curiosity_activity%'")->fetchColumn()===1,
    'Independent worker posts one authorized trial even when no ordinary saved result remains');
$write(['trial'=>$trial]);
$pdo->exec("UPDATE agent_discovery_v1 SET policy_revision='stale'");
scope_check(!$scopes(),'A changed binding cannot be selected');
$write(['trial'=>['message_id'=>5]+$trial]);
scope_check(!$scopes(),'Already delivered trial is skipped');
$pdo->exec("CREATE TABLE agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY,conversation_id INTEGER UNIQUE);
    INSERT INTO agent_main_feeds_v1 VALUES(1,170);
    CREATE TABLE vp3_hardware_owned_units_v1(id TEXT,owner_user_id INT,installation_status TEXT);
    INSERT INTO vp3_hardware_owned_units_v1 VALUES('a',1,'active'),('b',1,'active');
    CREATE TABLE vp3_hardware_owned_events_v1(unit_id TEXT,event_sequence INT,owner_user_id INT,event_type TEXT,created_at INT,detail_json TEXT)");
$bench=static function(int $seq,string $unit,string $test,string $result)use($pdo,$now):void{
    $pdo->prepare("INSERT INTO vp3_hardware_owned_events_v1 VALUES(?,?,1,'bench_report',?,?)")
        ->execute([$unit,$seq,$now,json_encode(compact('test','result'))]);
};
$bench(1,'a','audio','failed');
$bench(2,'b','audio','failed');
$bench(3,'a','display','passed');
scope_check((int)$scopes()[0]['first_pending']===1,'First unresolved unit has an independent turn');
$bench(4,'a','audio','passed');
scope_check((int)$scopes()[0]['first_pending']===2,'A retest retires only the matching device and test');
$pdo->prepare("INSERT INTO agent_personal_settings_v1 VALUES(1,17,'hardware','notices',1,?)")
    ->execute([json_encode(['bench'=>2,'offer'=>0])]);
scope_check(!$scopes(),'Already tracked failures cannot wake the worker again');
scope_check((bool)$pdo->query('SELECT COUNT(*) FROM agent_activity_state')->fetchColumn()!==$closed,'No browser heartbeat created');
echo 'DELIVERY_RECOVERY_V9=PASS '.($closed?'closed':'open')."\n";
