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
[$readFailure]=$failedScan(false);
scope_check($readFailure['phase']==='Reading the connected site'&&$readFailure['reason_code']==='storage_contention',
    'a database lock during the read is distinguished from a failed report save');
[$saveFailure,$failedRun]=$failedScan(true);
scope_check($saveFailure['phase']==='Saving the site report'&&$saveFailure['reason_code']==='storage_error',
    'a failed POS report update after a successful read is attributed to the save');
foreach(['agent_workflow_actions','agent_workflow_receipts'] as $table){
    $pdo->prepare("UPDATE $table SET result_json=? WHERE run_id=? AND status='failed'")
        ->execute([json_encode(['failure_phase'=>'binding','failure_cause'=>'storage_error']),$failedRun['id']]);
}
$legacy=vp3_initiative_runtime_failure_v1($pdo,1,$failedRun,true);
scope_check($legacy['phase']==='Connected site scan (exact phase unavailable)'&&$legacy['evidence']==='receipt',
    'legacy failures do not attribute an unknown phase to Chat access');
echo "TRIAL_INPUTS_V7=PASS\n";
