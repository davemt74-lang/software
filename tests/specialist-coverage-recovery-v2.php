<?php
declare(strict_types=1);

// Disposable native SQLite fixture. No production service, long-running worker,
// remote provider or real phone participates in this test.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-initiative-connected-sites-v1.php';

// Reproduce two consecutive deadlocks at the actual receipt INSERT after the
// native scan has already committed, followed by a success on the same lease.
final class ReceiptDeadlockStatement extends PDOStatement
{
    public static int $writes=0;
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        if(str_contains($this->queryString,'INSERT INTO agent_workflow_receipts')&&++self::$writes<=2){
            $error=new PDOException('Simulated receipt deadlock');
            $error->errorInfo=['40001',1213,'fixture'];throw $error;
        }
        return parent::execute($params);
    }
}
$pdo->exec('UPDATE vp3_connected_site_reports_v1 SET checked_at=checked_at-301,verified_at=verified_at-301 WHERE owner_user_id=1');
vp3_initiative_connected_sites_schedule_v1($pdo,$one,$binding);
$jobs=scope_runs(1,17,'initiative.prepare');
$job=end($jobs);$goal=json_decode($job['goal'],true,32,JSON_THROW_ON_ERROR);
$claim=scope_claim($one,(int)$job['id']);
$calls=0;
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ReceiptDeadlockStatement::class]);
try{
    $result=vp3_initiative_execute_v1($pdo,$one,$claim,allowDelivery:false,
        connectedSitesTransport:static function(...$args)use(&$calls){
            ++$calls;
            return trial_site_transport_v7(...$args);
        });
}finally{$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]);}
scope_check($calls===2&&ReceiptDeadlockStatement::$writes===3&&trial_site_receipt_v7($pdo,$claim,$goal,$result)
    &&(int)$pdo->query('SELECT COUNT(*) FROM agent_workflow_receipts WHERE run_id='.(int)$claim['run_id'])->fetchColumn()===1,
    'two local receipt deadlocks recover on the same claim with one discovery, one POS request and one receipt');
$calls=0;
$duplicate=vp3_site_scan_receipt_v1($pdo,static fn()=>throw new LogicException('Committed lease should not be reclaimed.'),
    static function()use(&$calls):never{
        ++$calls;$e=new PDOException('After commit');$e->errorInfo=['40001',1213];throw $e;
    },$one,$claim);
scope_check($calls===1&&$duplicate['duplicate']&&$duplicate['receipt_id']===$result['receipt']['receipt_id'],
    'the exact persisted success is recognized after a post-commit read failure');

// Recheck the backlog independently of any page progress or evidence changes.
foreach(array_keys($definitions) as $role){
    $now=time();
    $source=['role'=>$role,'coverage'=>'limited','found'=>0,'evidence'=>hash('sha256',$role)];
    $initial=vp3_review_initial_v2(['id'=>$role],$now-3600);
    foreach([[['waiting'=>9],30],[['expired'=>1],30],[['waiting'=>1],60],[['running'=>1],120],[['paused'=>1],300]] as [$work,$delay]){
        $row=['workload'=>$work,'failures'=>5]+$initial;
        $token=vp3_review_claim_v2($row,$now);
        if(!$token||!vp3_review_finish_v2($row,$token,$source,$now)||$row['retry_epoch']!==$now+$delay
            ||$row['checked_epoch']||$row['next_review_epoch']!==$initial['next_review_epoch'])
            throw new LogicException("Backlog interval or coverage changed for $role");
    }
    $token=vp3_review_claim_v2($row,$now+300);
    vp3_review_finish_v2($row,$token,['coverage'=>'unconfigured']+$source,$now+300);
    $facts=vp3_specialist_review_facts_v1($row,$now+301);
    if($facts['review_reason']!=='source_inactive'||$row['failures']||$row['checked_epoch']
        ||$row['retry_epoch']!==$now+600||$facts['coverage_wait_seconds']<3600)
        throw new LogicException("Missing inactive-source evidence for $role");
    $token=vp3_review_claim_v2($row,$now+600);
    vp3_review_finish_v2($row,$token,['coverage'=>'ready']+$source,$now+600);
    if(isset($row['inactive_since_epoch'])||$row['checked_epoch']!==$now+600)
        throw new LogicException("Reactivation failed for $role");
}
scope_check(count($definitions)===28,'28 roles distinguish inactive sources, pending work, checked coverage and reactivation');

// Eight records exceed both recent-item windows. The ninth belongs to another owner.
for($i=1;$i<=9;++$i){
    $id=3400+$i;
    [$owner,$agent,$chat]=$i===9?[2,19,190]:[1,17,170];
    $pdo->prepare("INSERT INTO agent_memory_items (id,user_id,user_agent_id,memory_type,subject,memory_text,memory_hash,
        memory_scope_version,confidence,occurrence_count,first_seen_at,last_seen_at,is_active,metadata_json)
        VALUES (?,?,?,'task','Test task','Existing task',?,410,.95,1,NOW(),NOW(),1,?)")
        ->execute([$id,$owner,$agent,'case'.$id,json_encode(['task_status'=>'open'])]);
    $pdo->prepare("INSERT INTO agent_workflow_runs (owner_user_id,agent_id,workflow_type,source_kind,source_key,goal,
        status,execution_target,capability_key) VALUES (?,?,'initiative','agent_initiative',?,?,'completed','cloud','initiative.prepare')")
        ->execute([$owner,$agent,'office-entry:'.$id,json_encode(['primary'=>'task:'.$id,'office_entry'=>true])]);
    $pdo->exec("INSERT INTO artist_transcript_sessions_v172 VALUES($id,$owner,$chat,'Fixture recording','draft',NOW(),NOW(),'{}');
        INSERT INTO artist_transcript_master_analysis_v237 (session_id,source_hash,analysis_json,generated_at)
            VALUES ($id,'x','{}',NOW())");
}
foreach(['tasks'=>6,'transcripts'=>4] as $id=>$pageSize){
    $stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$one,$id,true));
    $epoch=vp3_role_epoch_v3($one,$id,$stamp);
    $row=vp3_review_initial_v2($stamp,time()-300);
    for($turn=0;$turn<6;$turn++){
        if($turn===2){
            // The visible follow-up count stays at zero but the underlying
            // source version changes. Another full traversal is required.
            if($id==='tasks')$pdo->exec("UPDATE agent_memory_items SET memory_text='Changed work' WHERE id=3408");
            else $pdo->exec("UPDATE artist_transcript_master_analysis_v237 SET generated_at='2020-01-01 00:00:00' WHERE session_id=3408");
        }
        $now=time()+60*$turn;
        $token=vp3_review_claim_v2($row,$now);
        $offset=$row['review_offset']??0;
        $result=vp3_review_window_v1($pdo,$one,$binding,$id,['stamp'=>$stamp,'review_offset'=>$offset]);
        [$result,$row['scan_v7']]=vp3_review_scan_v7($row,$result,$epoch,$now);
        if($offset!==($turn%2?$pageSize:0)||!$token||!vp3_review_finish_v2($row,$token,$result,$now)
            ||($turn===5)!==($row['checked_epoch']===$now))throw new LogicException("Unverified page $turn for $id");
        $row['role_epoch']=$epoch;
    }
    $ordinary=vp3_coordination_sources_v1($pdo,$one,$binding,specialistOnly:$id);
    scope_check($ordinary['coverage'][$id]==='limited'&&!isset($ordinary['review_page'])&&!str_contains(json_encode($row),'Fixture recording'),
        "$id restarts on a changed source and requires two matching owner-only traversals without changing the feed window");
}
echo "SPECIALIST_COVERAGE_RECOVERY_V2=PASS\n";
