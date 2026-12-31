<?php
declare(strict_types=1);

// Use a disposable MariaDB server. The second connection is a real production
// claimant, result writer or expired-lease recovery process, never a model call.
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if(PHP_SAPI!=='cli'||!str_starts_with($dsn,'mysql:')||str_contains($dsn,'dbname='))exit(64);
$worker=$argv[1]??'';
$name=$worker?($argv[2]??''):'vp3_lock_order_'.bin2hex(random_bytes(6));
if(!preg_match('/^vp3_lock_order_[0-9a-f]{12}$/D',$name))exit(64);
$login=getenv('VP3_TEST_MYSQL_USER')?:'root';
$password=(string)getenv('VP3_TEST_MYSQL_PASS');
$admin=new PDO($dsn,$login,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if(!$worker)$admin->exec("CREATE DATABASE $name");
putenv("VP3_IMAGE_TEST_DSN=$dsn;dbname=$name");
putenv("VP3_IMAGE_TEST_USER=$login");
putenv("VP3_IMAGE_TEST_PASSWORD=$password");
require __DIR__.'/fixtures/image-generation-v1.php';
$pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
$owner=['id'=>1,'is_active'=>1];
function lock_order_check(bool $ok,string $message):void{
    if(!$ok)throw new RuntimeException($message);
    echo "PASS $message\n";
}
function lock_order_seed(PDO $pdo,int $uid):int{
    $pdo->prepare("INSERT INTO agent_workflow_runs(owner_user_id,workflow_type,source_kind,dedupe_key,title,status,capability_key)
        VALUES(?,'initiative','agent_initiative',?,'Synthetic lock test','approved','initiative.prepare')")
        ->execute([$uid,bin2hex(random_bytes(32))]);
    $run=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO agent_workflow_actions(run_id,owner_user_id,sequence_no,label,status,capability_key)
        VALUES(?,?,1,'Synthetic action','queued','initiative.prepare')")->execute([$run,$uid]);
    return $run;
}
if($worker){
    $run=(int)$argv[3];
    $ok=match($worker){
        'claim'=>agent_job_claim_run_v1900($pdo,$owner,$run,'cloud','fixture')!==null,
        'recover'=>agent_job_recover_expired_v1900($pdo,$owner,1,$run)['recovered']===1,
        'result'=>!empty(agent_job_record_result_v1900($pdo,$owner,$run,(int)$argv[4],str_repeat('a',64),
            'fixture-'.$run,true,'Completed.')['receipt_id']),
    };
    exit($ok?0:1);
}
try{
    foreach(['claim','recover','result'] as $mode){
        $run=lock_order_seed($pdo,1);
        $other=lock_order_seed($pdo,2);
        $action=0;
        if($mode!=='claim'){
            $claim=agent_job_claim_run_v1900($pdo,$owner,$run,'cloud','fixture');
            $action=(int)$claim['action']['id'];
            $pdo->prepare("UPDATE agent_workflow_runs SET lease_token=?,lease_expires_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND) WHERE id=?")
                ->execute([str_repeat('a',64),$mode==='recover'?-60:60,$run]);
        }
        $pdo->beginTransaction();
        $pdo->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
        $child=proc_open([PHP_BINARY,__FILE__,$mode,$name,$run,$action],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($child))throw new RuntimeException('Worker failed to start');
        try{
            $until=microtime(true)+4;
            $ownerConn=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
            do{
                $lock=$admin->query("SELECT l.lock_table,l.lock_index FROM information_schema.innodb_lock_waits w
                    JOIN information_schema.innodb_locks l ON w.requested_lock_id=l.lock_id
                    JOIN information_schema.innodb_trx t ON t.trx_id=w.blocking_trx_id
                    WHERE t.trx_mysql_thread_id=$ownerConn LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if($lock)break;
                usleep(150000);
            }while(microtime(true)<$until);
            lock_order_check($lock&&str_contains($lock['lock_table'],'users')&&$lock['lock_index']==='PRIMARY',
                "$mode is waiting at the owner primary key");
            $admin->exec("USE $name");
            lock_order_check(agent_job_claim_run_v1900($admin,['id'=>2,'is_active'=>1],$other,'cloud','other')!==null,
                "$mode does not block another owner");
            // With inverted order the child holds the run while requesting the
            // owner foreign key. Acquiring this lock would close the cycle.
            $pdo->query("SELECT id FROM agent_workflow_runs WHERE id=$run FOR UPDATE")->fetchColumn();
            $pdo->commit();
        }finally{
            if($pdo->inTransaction())$pdo->rollBack();
            $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);
            fclose($pipes[1]);fclose($pipes[2]);
            $exit=proc_close($child);
        }
        lock_order_check($exit===0&&$stdout===''&&$stderr==='',"$mode completed after owner release");
        $final=$pdo->query("SELECT status FROM agent_workflow_runs WHERE id=$run")->fetchColumn();
        lock_order_check($final===['claim'=>'executing','recover'=>'approved','result'=>'completed'][$mode],"$mode has the expected state");
    }
    require_once dirname(__DIR__).'/includes/team-presence-poll-v1.php';
    $pdo->exec("CREATE TABLE team_user_presence(user_id INT UNSIGNED PRIMARY KEY,page_key VARCHAR(60),
        context_label VARCHAR(190),last_seen_at DATETIME,FOREIGN KEY(user_id) REFERENCES users(id)) ENGINE=InnoDB");
    lock_order_check(vp3_team_poll_touch_v1($pdo,1,'chat','Test'),'First Team Chat poll registers presence');
    $pdo->exec("UPDATE team_user_presence SET last_seen_at=NOW()-INTERVAL 6 SECOND");
    $was=(int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
    $admin->beginTransaction();
    $admin->query('SELECT id FROM users WHERE id IN (1,2) FOR UPDATE')->fetchAll();
    $started=microtime(true);
    lock_order_check(vp3_team_poll_touch_v1($pdo,1,'chat','Next')
        &&$pdo->query('SELECT context_label FROM team_user_presence WHERE user_id=1')->fetchColumn()==='Next'
        &&microtime(true)-$started<.9,'An existing Team Chat presence refresh bypasses a held owner');
    lock_order_check(!vp3_team_poll_touch_v1($pdo,2,'chat','Test')&&!$pdo->inTransaction(),
        'A first poll yields when a different transaction owns the account row');
    $admin->rollBack();
    $admin->beginTransaction();
    $admin->query('SELECT user_id FROM team_user_presence WHERE user_id=1 FOR UPDATE')->fetchColumn();
    $started=microtime(true);
    lock_order_check(!vp3_team_poll_touch_v1($pdo,1,'home','Return')&&microtime(true)-$started<2.5
        &&(int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn()===$was,
        'Contested presence yields without disabling Chat or leaking a lock timeout');
    $admin->rollBack();
    lock_order_check(vp3_team_poll_touch_v1($pdo,2,'chat','Test')&&vp3_team_poll_touch_v1($pdo,1,'home','Return'),
        'Both profiles can refresh after release');
    require_once dirname(__DIR__).'/includes/agent-initiative-storage-recovery-v1.php';
    // Hold an owner beyond the complete two-second retry budget. Reuse
    // the exact same PDO connection to prove another account can progress.
    $otherOwner=['id'=>2,'is_active'=>1];
    $timed=static function(string $label,callable $work)use($pdo,$was,$otherOwner):void{
        $metadata=(int)$pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
        $at=hrtime(true);
        try{$blocked=$work()===false;}
        catch(PDOException $e){$blocked=($e->errorInfo[1]??0)===1205;}
        $ms=(int)((hrtime(true)-$at)/1_000_000);
        lock_order_check($blocked&&$ms<2000&&!$pdo->inTransaction()
            &&(int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn()===$was
            &&(int)$pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn()===$metadata,
            "$label yields after $ms ms and restores session deadlines");
        $other=lock_order_seed($pdo,2);
        $otherClaim=agent_job_claim_run_v1900($pdo,$otherOwner,$other,'cloud',agent_worker_cloud_worker_id_v1910(2));
        lock_order_check(!empty(agent_worker_cloud_result_v1910($pdo,$otherOwner,$otherClaim,true,'Other owner completed.')['receipt_id']),
            "$label leaves the same worker available to the second owner");
    };
    $unclaimed=lock_order_seed($pdo,1);
    $pending=lock_order_seed($pdo,1);
    $live=agent_job_claim_run_v1900($pdo,$owner,$pending,'cloud',agent_worker_cloud_worker_id_v1910(1));
    vp3_initiative_intent_v30($pdo,$owner,$live);
    $admin->beginTransaction();
    $admin->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
    $timed('Claim',static fn()=>agent_job_claim_run_v1900($pdo,$owner,$unclaimed,'cloud','fixture'));
    $timed('Save',static fn()=>vp3_ob1_save_checked_v1($pdo,static function()use($pdo,$owner,$live){
        $pdo->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
        return agent_worker_cloud_result_v1910($pdo,$owner,$live,true,'One result');
    },false));
    $timed('Failure receipt',static fn()=>agent_worker_cloud_result_v1910($pdo,$owner,$live,false,'Unknown result',[],'storage',false));
    $pdo->exec("UPDATE agent_workflow_runs SET lease_expires_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=$pending");
    $timed('Recovery',static fn()=>agent_job_recover_expired_v1900($pdo,$owner,1,$pending)['failed']!==0);
    $admin->rollBack();
    $held=agent_job_recover_expired_v1900($pdo,$owner,1,$pending);
    lock_order_check($held['failed']===1&&$pdo->query("SELECT last_error_class FROM agent_workflow_runs WHERE id=$pending")->fetchColumn()==='outcome_uncertain'
        &&!agent_job_claim_run_v1900($pdo,$owner,$pending,'cloud',agent_worker_cloud_worker_id_v1910(1)),
        'An independently committed intent prevents redispatch after blocked save and failure writes');
    $run=lock_order_seed($pdo,1);
    $claim=agent_job_claim_run_v1900($pdo,$owner,$run,'cloud',agent_worker_cloud_worker_id_v1910(1));
    $saved=agent_worker_cloud_result_v1910($pdo,$owner,$claim,true,'Private preparation completed.');
    $config=['db'=>['dsn'=>getenv('VP3_IMAGE_TEST_DSN'),'user'=>$login,'pass'=>$password]];
    $connection=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $admin->exec("KILL CONNECTION $connection");
    lock_order_check(vp3_initiative_committed_v1($pdo,$owner,$claim,$saved)
        &&!vp3_initiative_committed_v1($pdo,['id'=>2],$claim,$saved),
        'A separate read after disconnect confirms only the committed owner and claim');
}finally{
    if(!isset($connection)&&$pdo->inTransaction())$pdo->rollBack();
    if($admin->inTransaction())$admin->rollBack();
    $admin->exec("DROP DATABASE $name");
}
