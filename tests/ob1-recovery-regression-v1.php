<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('VP3_IMAGE_TEST_DSN'))exit(64);
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';

// Inject the actual production SQLSTATE at the final run update, after the
// assignment and receipt writes. The database is disposable and transport-free.
$run=scope_make_plan($one,17,'Assessment save recovery');
$claim=scope_claim($one,$run);
$calls=$writes=0;
$conflict=static function(int $code):PDOException{
    $e=new PDOException('Simulated conflict');
    $e->errorInfo=[$code===1213||$code===0?'40001':'HY000',$code,'Simulated conflict'];
    return $e;
};
$pdo->sqliteCreateFunction('test_conflict',static function()use(&$writes,$conflict){
    if(++$writes===1)throw $conflict(1213);
    return 1;
});
$pdo->exec("CREATE TRIGGER test_conflict BEFORE UPDATE OF status ON agent_workflow_runs
    WHEN NEW.status='completed' AND NEW.id=$run BEGIN SELECT test_conflict(); END");
$result=vp3_initiative_execute_v1($pdo,$one,$claim,static function()use(&$calls){
    ++$calls;return '{"jobs":[]}';
});
scope_check($result['ok']&&$result['reason']==='completed'&&$writes===2&&$calls===1,'1213 at save repeats only SQL');
scope_check((int)$pdo->query("SELECT COUNT(*) FROM agent_workflow_receipts WHERE run_id=$run")->fetchColumn()===1,
    'Only one receipt survives a save retry');
$policy=vp3_initiative_policy_v1($one,17);
$rows=vp3_initiative_runtime_assessment_rows_v1($pdo,1,17,$policy,true,false,exactRun:$run);
scope_check(count($rows)===1&&vp3_initiative_runtime_assessment_v1($rows[0])['ob1_save_retries']===1,
    'DDD shows one verified save retry');
$duplicate=agent_worker_cloud_result_v1910($pdo,$one,$claim,true,'Ignored replay');
scope_check($duplicate['duplicate']&&$duplicate['receipt_id']===$result['receipt']['receipt_id'],'Receipt replay is idempotent');

$pdo->exec('CREATE TABLE scratch_saves (key_id INTEGER PRIMARY KEY)');
foreach([1205,1213,0,1020,3572,1062,2006,2013] as $number){
    $attempts=0;
    try{
        $saved=vp3_ob1_save_checked_v1($pdo,static function(int $retry)use($pdo,&$attempts,$number,$conflict){
            ++$attempts;
            $pdo->exec('INSERT INTO scratch_saves VALUES(1)');
            if(!$retry)throw $conflict($number);
            return ['retry'=>$retry];
        },true);
        $ok=$saved['retry']===1&&$attempts===2;
    }catch(PDOException $e){
        $ok=$attempts===1&&in_array($number,[1062,2006,2013],true);
    }
    $expected=in_array($number,[1062,2006,2013],true)?0:1;
    scope_check($ok&&!$pdo->inTransaction()&&(int)$pdo->query('SELECT count(*) FROM scratch_saves')->fetchColumn()===$expected,
        'Rollback and bounded replay for database code '.$number);
    $pdo->exec('DELETE FROM scratch_saves');
}
$attempts=0;
try{
    vp3_ob1_save_checked_v1($pdo,static function()use(&$attempts,$conflict){
        ++$attempts;throw $conflict(1213);
    },false);
}catch(PDOException){}
scope_check($attempts===3&&!$pdo->inTransaction(),'Repeated conflict stops after two retries');
$pdo->beginTransaction();
try{vp3_ob1_save_checked_v1($pdo,static fn()=>[],false);}catch(RuntimeException $e){$blocked=$e->getCode()===409;}
scope_check(!empty($blocked)&&$pdo->inTransaction(),'Nested save cannot commit an outer transaction');
$pdo->rollBack();

$lease=scope_make_plan($one,17,'Recover interrupted assessment');
$leased=scope_claim($one,$lease);
$stale=static fn()=>vp3_initiative_stale_ids_v1($pdo,1,17,$policy);
scope_check(!$stale(),'Live lease stays with the original worker');
$pdo->exec("UPDATE agent_workflow_runs SET lease_expires_at='2001-01-01 00:00:00' WHERE id=$lease");
scope_check($stale()===[$lease]&&!vp3_initiative_stale_ids_v1($pdo,2,17,$policy)
    &&!vp3_initiative_stale_ids_v1($pdo,1,18,$policy)
    &&!vp3_initiative_stale_ids_v1($pdo,1,17,$policy+['different'=>true]),'Recovery requires the full binding');
$recovery=agent_job_recover_expired_v1900($pdo,$one,1,$lease);
scope_check($recovery['recovered']===1&&!$stale()&&!agent_worker_cloud_active_row_v1910($pdo,$one,$leased),
    'Expired lease is relinquished once');
scope_check(!agent_job_claim_run_v1900($pdo,$one,$lease,'cloud',agent_worker_cloud_worker_id_v1910(1)),
    'Retry backoff still applies');

// Between attempts, a different worker may take the lease. The old worker
// must discard its cached answer, without writing a failure for the new owner.
$pdo->exec('DROP TRIGGER test_conflict');
$lost=$lease;
$pdo->exec("UPDATE agent_workflow_runs SET next_attempt_at=UTC_TIMESTAMP() WHERE id=$lost");
$pdo->exec("UPDATE agent_workflow_actions SET available_at=UTC_TIMESTAMP() WHERE run_id=$lost");
$lostClaim=scope_claim($one,$lost);
$pdo->sqliteCreateFunction('lose_claim',static function()use($pdo,$lost,$conflict){
    $GLOBALS['imageFixtureTransactionObserver']=static function()use($pdo,$lost){
        unset($GLOBALS['imageFixtureTransactionObserver']);
        $pdo->exec("UPDATE agent_workflow_runs SET lease_token='changed' WHERE id=$lost");
    };
    throw $conflict(1213);
});
$pdo->exec("CREATE TRIGGER lose_claim BEFORE UPDATE OF status ON agent_workflow_runs
    WHEN NEW.status='completed' AND NEW.id=$lost BEGIN SELECT lose_claim(); END");
$attempts=0;
$res=vp3_initiative_execute_v1($pdo,$one,$lostClaim,static function()use(&$attempts){
    ++$attempts;return '{"jobs":[]}';
});
scope_check($attempts===1&&!$res['ok']&&$res['reason']==='execution_no_longer_active'
    &&!(int)$pdo->query("SELECT count(*) FROM agent_workflow_receipts WHERE run_id=$lost")->fetchColumn(),
    'A superseded lease cannot save or fail another worker’s run');

// The database commits successfully, but the driver loses the acknowledgement.
// The checked writer must consult the committed proof once, even if the error
// looks like a statement conflict, and cannot enter the write callback twice.
final class Ob1LostAckPDO extends PDO
{
    public function commit():bool
    {
        parent::commit();
        $e=new PDOException('Simulated missing commit response');
        $e->errorInfo=['HY000',2013,'fixture'];
        throw $e;
    }
}
$lostAck=new Ob1LostAckPDO('sqlite::memory:');
$lostAck->exec('CREATE TABLE durable(id INTEGER PRIMARY KEY)');
foreach([true,false] as $proof){
    $writes=$reads=0;
    $lostAck->exec('DELETE FROM durable');
    try{
        $value=vp3_ob1_save_checked_v1($lostAck,
            static function()use($lostAck,&$writes):array{
                ++$writes;
                $lostAck->exec('INSERT INTO durable VALUES(1)');
                return ['receipt_id'=>1];
            },false,
            static function(array $value)use($lostAck,$proof,&$reads):bool{
                ++$reads;
                return $proof&&(int)$lostAck->query('SELECT id FROM durable')->fetchColumn()===$value['receipt_id'];
            });
        $accepted=$value['receipt_id']===1;
    }catch(PDOException $e){
        if(($e->errorInfo[1]??0)!==2013)throw $e;
        $accepted=false;
    }
    scope_check($accepted===$proof&&$reads===1&&$writes===1&&!$lostAck->inTransaction(),
        $proof?'A committed receipt settles a lost response without replay':'Missing proof never authorizes replay or a success claim');
}
