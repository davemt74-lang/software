<?php
declare(strict_types=1);

// Independent rehearsal of the primary fixture. It earns no elapsed trial time.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-initiative-connected-sites-v1.php';
$schema=static fn()=>$pdo->query("SELECT name,sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name")->fetchAll();
$before=$schema();
$reader=static function(string $id)use($pdo,$one,$binding):array{
    $access=vp3_specialist_runtime_access_v1($pdo,$one,$id,true);
    return vp3_business_discovery_v5($pdo,$one,$binding,$id,['stamp'=>vp3_specialist_runtime_stamp_v1($access)]);
};
$beforeProfile=$reader('profile');$beforeCatalog=$reader('marketing');
scope_check($beforeProfile['coverage']==='limited'&&$beforeCatalog['coverage_detail']['catalog']==='unconfigured',
    'a partial Profile import and empty catalog are held on the primary account');
scope_check(trial_watch_v7($pdo,$one,$watched)&&trial_exact_observation_v7($pdo,$one,$binding)
    &&!trial_watch_v7($pdo,$one,$watched),'an exact watch is independently verified and a repeat respects its deadline');
profile_analytics_period_fixture_row_v1($pdo,'profile_events',$pendingEvent7);
trial_catalog_v7($pdo);
$profile=$reader('profile');$catalog=$reader('marketing');
scope_check($profile['coverage']==='ready'&&$catalog['coverage']==='ready'&&$profile['found']&&$catalog['found']
    &&$profile['evidence']!==$beforeProfile['evidence']&&$catalog['evidence']!==$beforeCatalog['evidence'],
    'the current Profile reply and Marketing offer verify together after import');
scope_check($before===$schema()&&count(array_filter(vp3_specialist_cycle_access_v1($pdo,$one),
    static fn($r)=>$r['allowed']&&$r['activity_mode']==='proactive'))===28,'same schema, owner and 28 permissions after import');

// An already-due POS location. Only the isolated rehearsal seeds a past observation.
$pdo->exec('UPDATE vp3_connected_site_reports_v1 SET checked_at=checked_at-301,verified_at=verified_at-301 WHERE owner_user_id=1');
vp3_initiative_connected_sites_schedule_v1($pdo,$one,$binding);
$jobs=scope_runs(1,17,'initiative.prepare');
scope_check(count($jobs)===1,'one eligible location creates one preparation');
$job=end($jobs);$goal=json_decode($job['goal'],true,32,JSON_THROW_ON_ERROR);
scope_check($goal['tool']==='connected-sites.scan','the preparation belongs to the existing site reader');
$claim=scope_claim($one,(int)$job['id']);
$calls=0;
$result=vp3_initiative_execute_v1($pdo,$one,$claim,
    static fn()=>throw new LogicException('Unexpected model call.'),allowDelivery:false,
    connectedSitesTransport:static function(...$args)use(&$calls){
        ++$calls;
        return trial_site_transport_v7(...$args);
    });
scope_check($calls===2&&trial_site_receipt_v7($pdo,$claim,$goal,$result),
    'one discovery and one simulated POS read yield a matching native report, action and receipt');
$wrong=$result;$wrong['receipt']['receipt_id']++;
scope_check(!trial_site_receipt_v7($pdo,$claim,$goal,$wrong),'a different workflow receipt supplies no credit');
vp3_initiative_connected_sites_schedule_v1($pdo,$one,$binding);
scope_check(count(scope_runs(1,17,'initiative.prepare'))===1&&!scope_messages(),'no second scan or Chat post before the deadline');
$pdo->exec("UPDATE vp3_connected_site_reports_v1 SET state='unavailable' WHERE owner_user_id=1");
scope_check(!trial_site_receipt_v7($pdo,$claim,$goal,$result),'a saved completion cannot verify an unavailable report');

// Compare the same scan failing before a read and after a successful POS response.
// The scheduled job, failed receipt, rollback and DDD projection are all real.
$failedScan=static function(bool $blockSave)use($pdo,$one,$binding):array{
    $pdo->exec('UPDATE vp3_connected_site_reports_v1 SET checked_at=checked_at-601 WHERE owner_user_id=1');
    $before=$pdo->query('SELECT * FROM vp3_connected_site_reports_v1 WHERE owner_user_id=1')->fetchAll();
    vp3_initiative_connected_sites_schedule_v1($pdo,$one,$binding);
    $runs=scope_runs(1,17,'initiative.prepare');
    $run=end($runs);
    $claim=scope_claim($one,(int)$run['id']);
    if($blockSave)$pdo->exec("CREATE TEMP TRIGGER block_pos_write BEFORE UPDATE ON vp3_connected_site_reports_v1
        BEGIN SELECT RAISE(ABORT,'PRIVATE POS WRITE'); END");
    $calls=0;
    try{
        $result=vp3_initiative_execute_v1($pdo,$one,$claim,allowDelivery:false,
            connectedSitesTransport:static function(...$args)use(&$calls,$blockSave){
                ++$calls;
                if(!$blockSave){
                    $error=new PDOException('PRIVATE POS READ');
                    $error->errorInfo=['HY000',1205,'PRIVATE DRIVER DETAIL'];
                    throw $error;
                }
                return trial_site_transport_v7(...$args);
            });
    }finally{
        if($blockSave)$pdo->exec('DROP TRIGGER block_pos_write');
    }
    $runs=scope_runs(1,17,'initiative.prepare');
    $run=end($runs);
    $failure=vp3_initiative_runtime_failure_v1($pdo,1,$run,true);
    $proof=$pdo->prepare('SELECT result_json FROM agent_workflow_receipts WHERE run_id=? AND status=\'failed\'');
    $proof->execute([$run['id']]);
    $receipts=$proof->fetchAll(PDO::FETCH_COLUMN);
    scope_check(!$result['ok']&&$calls===($blockSave?2:1)&&count($receipts)===1&&$failure['evidence']==='receipt'
        &&!str_contains($receipts[0].json_encode($failure),'PRIVATE')&&!$pdo->inTransaction()
        &&$before===$pdo->query('SELECT * FROM vp3_connected_site_reports_v1 WHERE owner_user_id=1')->fetchAll()
        &&!scope_messages(),'a failed scan leaves one safe receipt, preserves the report and does not repeat the site call');
    return [$failure,$run];
};
[$readFailure,$readRun]=$failedScan(false);
$lock=$readFailure['storage_diagnostic']??[];
scope_check(($lock['stage']??null)==='tool'&&$lock['code']==='storage_contention'&&$lock['sqlstate']==='HY000'
    &&$lock['database_code']===1205&&preg_match('/^[0-9a-f]{12}$/D',$lock['reference'])&&count($lock)===5,
    'the DDD read has a stable reference and bounded lock codes without the exception text');
scope_check($readFailure['phase']==='Reading the connected site'&&$readFailure['reason_code']==='storage_contention',
    'a database lock during the read is distinguished from a failed report save');
[$saveFailure,$failedRun]=$failedScan(true);
scope_check($saveFailure['phase']==='Saving the site report'&&$saveFailure['reason_code']==='storage_error',
    'a failed POS report update after a successful read is attributed to the save');
scope_check(($saveFailure['storage_diagnostic']['stage']??null)==='commit',
    'the save failure is bound to its actual phase');
$pdo->prepare("UPDATE agent_workflow_actions SET result_json='{}' WHERE run_id=? AND status='failed'")->execute([$failedRun['id']]);
$stale=vp3_initiative_runtime_failure_v1($pdo,1,$failedRun,true);
scope_check($stale['evidence']==='action'&&!isset($stale['storage_diagnostic']),
    'a mismatched receipt cannot provide a database diagnosis');
foreach(['agent_workflow_actions','agent_workflow_receipts'] as $table){
    $pdo->prepare("UPDATE $table SET result_json=? WHERE run_id=? AND status='failed'")
        ->execute([json_encode(['failure_phase'=>'binding','failure_cause'=>'storage_error']),$failedRun['id']]);
}
$legacy=vp3_initiative_runtime_failure_v1($pdo,1,$failedRun,true);
scope_check($legacy['phase']==='Connected site scan (exact phase unavailable)'&&$legacy['evidence']==='receipt'&&!isset($legacy['storage_diagnostic']),
    'legacy failures do not attribute an unknown phase to Chat access');
// The general assessment catch must preserve the original recovery cause and
// add the same restricted evidence as an independently executed site scan.
require_once dirname(__DIR__).'/includes/agent-initiative-engagement-status-v1.php';
$plan=scope_make_plan($one,17,'Test a failed assessment');
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$plan),static function(){
    $error=new PDOException('PRIVATE SQL');
    $error->errorInfo=['42S22',1054,'PRIVATE SQL'];
    throw $error;
},allowDelivery:false);
$failures=array_column(vp3_initiative_engagement_workflow_failures_v1($pdo,1,17,$binding),null,'run_id');
$assessment=$failures[$plan]??[];
$proof=$pdo->prepare("SELECT result_json FROM agent_workflow_receipts WHERE run_id=? AND status='failed'");
$proof->execute([$plan]);
$saved=json_decode($proof->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
scope_check(!$result['ok']&&$saved['failure_cause']==='storage_error'&&$assessment['specialist']==='ob1'
    &&$assessment['reason_code']==='storage_schema'&&$assessment['storage_diagnostic']['stage']==='assessment'
    &&$assessment['storage_diagnostic']['database_code']===1054&&$assessment['storage_diagnostic']['sqlstate']==='42S22'
    &&$failures[$readRun['id']]['storage_diagnostic']===$lock&&!str_contains(json_encode([$saved,$failures]),'PRIVATE'),
    'OB1 and the specialist share scoped storage evidence without changing the recovery cause');
$saved['storage_diagnostic']+=['query'=>'PRIVATE QUERY','file'=>'PRIVATE PATH'];
$encoded=json_encode($saved,JSON_THROW_ON_ERROR);
scope_check(!isset(agent_workflow_public_json_v1400($encoded)['storage_diagnostic'])
    &&agent_workflow_public_json_v1400($encoded,true)['storage_diagnostic']===$assessment['storage_diagnostic'],
    'general workflow projections exclude database evidence and initiative storage rejects unknown nested fields');
$saved['storage_diagnostic']['stage']='commit';
scope_check(!isset(agent_workflow_public_json_v1400(json_encode($saved,JSON_THROW_ON_ERROR),true)['storage_diagnostic']),
    'a contradictory diagnostic cannot enter a receipt');
$writes=0;$renewals=0;
$renew=static function()use(&$renewals,$one):array{++$renewals;return $one;};
$retry=vp3_site_scan_receipt_v1($pdo,$renew,static function(array $user)use(&$writes):array{
    if(++$writes===1){
        $error=new PDOException('private lock');
        $error->errorInfo=['40001',1213,'private lock'];
        throw $error;
    }
    return ['id'=>1];
},$one);
scope_check($writes===2&&$renewals===1&&$retry['id']===1,'one lock retries the saved receipt only after authorization');
foreach([1267,1062,1054,2006] as $code){
    $error=new PDOException('private');
    $error->errorInfo=['HY000',$code,'private'];
    scope_check(!vp3_initiative_lock_failure_v1($error),'non-lock database errors are not replayable');
}
$writes=0;
try{
    vp3_site_scan_receipt_v1($pdo,static fn()=>throw new RuntimeException('Revoked',403),
        static function()use(&$writes):never{
            ++$writes;$error=new PDOException('private timeout');$error->errorInfo=['HY000',1205];throw $error;
        },$one);
    throw new RuntimeException('Unexpected lease renewal');
}catch(RuntimeException $error){scope_check($writes===1&&$error->getCode()===403,'revoked authority denies receipt retry');}
// Inject one real preflight PDO failure into the SQLite fixture. Keep the
// production claim, scope recheck, retry decision, lease and receipt code intact.
final class TrialLockStatementV7 extends PDOStatement
{
    public static bool $trigger=true;
    public static bool $eyes=false;
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        if(self::$eyes&&str_contains($this->queryString,'FROM vp3_eyes_account_looks')){
            $error=new PDOException('WITHHELD EYES DIAGNOSTIC');
            $error->errorInfo=['HY000',1267,'PRIVATE JOIN DETAIL'];throw $error;
        }
        if(self::$trigger&&in_array('vp3_initiative_checked_access_v1',
            array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'),true)){
            self::$trigger=false;
            $error=new PDOException('WITHHELD DRIVER TEXT');
            $error->errorInfo=['40001',1213,'WITHHELD DRIVER TEXT'];throw $error;
        }
        return parent::execute($params);
    }
}
$lockedPlan=scope_make_plan($one,17,'Review one isolated lock');
$lockedClaim=scope_claim($one,$lockedPlan);
$statementClass=$pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[TrialLockStatementV7::class,[]]);
$paid=0;
try{
    $blocked=vp3_initiative_execute_v1($pdo,$one,$lockedClaim,static function()use(&$paid):string{++$paid;return '{}';},allowDelivery:false);
}finally{$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,$statementClass);}
$locked=agent_workflow_row_v1400($pdo,1,$lockedPlan);
$evidence=vp3_initiative_runtime_failure_v1($pdo,1,$locked,true);
scope_check(!TrialLockStatementV7::$trigger&&!$blocked['ok']&&$locked['status']==='approved'&&$paid===0
    &&$evidence['reason_code']==='storage_contention'&&$evidence['attempt']===1&&strtotime($evidence['retry_at'])>time()
    &&!str_contains(json_encode($evidence),'WITHHELD DRIVER TEXT'),
    'a confirmed Chat preflight deadlock rechecks access, preserves bounded evidence and schedules a same-run retry before inference');
$pdo->exec("UPDATE agent_workflow_runs SET next_attempt_at='2000-01-01 00:00:00' WHERE id=$lockedPlan;
    UPDATE agent_workflow_actions SET available_at='2000-01-01 00:00:00' WHERE run_id=$lockedPlan");
$fixed=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$lockedPlan),static function(string $prompt)use(&$paid):string{
    ++$paid;
    if($paid===1)return '{"jobs":[';
    scope_check(str_contains($prompt,'source_repair'),'planner correction uses the original validated assignment menu');
    return '{"jobs":[]}';
},allowDelivery:false);
scope_check($fixed['ok']&&$paid===2&&!scope_messages(),'one bounded JSON repair can recover the leased assessment without a post');
TrialLockStatementV7::$eyes=true;
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[TrialLockStatementV7::class,[]]);
try{
    vp3_connected_eyes_page_v5($pdo,['user'=>$one,'agent_id'=>17,'conversation_id'=>170],0);
    throw new RuntimeException('Missing consent join');
}catch(PDOException $error){
    $diagnostic=vp3_specialist_fault_public_v1(vp3_specialist_fault_v1($error,'inspection'));
    scope_check(($diagnostic['operation']??null)==='eyes_consent_join'&&$diagnostic['database_code']===1267
        &&($diagnostic['failure_build']??'')===Vp3CloudProcessV1::build()&&!str_contains(json_encode($diagnostic),'PRIVATE'),
        'a failed Agent Eyes consent join records only the comparison stage, installed build and safe database facts');
}finally{$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,$statementClass);}
echo "TRIAL_INPUTS_V7=PASS\n";
