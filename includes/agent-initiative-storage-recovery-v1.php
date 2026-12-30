<?php
declare(strict_types=1);

/**
 * A dropped COMMIT response is not proof that another write is safe.
 * Only the exact immutable receipt, action and completed run can confirm it.
 */
function vp3_initiative_committed_v1(PDO $pdo,array $user,array $claim,array $value):bool
{
    if(empty($value['receipt_id'])||!empty($value['duplicate']))return false;
    try{
        if($pdo->inTransaction())return false;
        return vp3_initiative_receipt_matches_v1($pdo,$user,$claim,$value);
    }catch(PDOException $e){
        // The driver may have lost its connection with the COMMIT reply.
        // Only reconnect to the same configured application database. The
        // replacement is local to this SELECT. Never rerun the write.
        $config=$GLOBALS['config']['db']??[];
        $dsn=trim((string)($config['dsn']??''));
        if(!in_array((int)($e->errorInfo[1]??0),[2006,2013,2055],true)
            ||!str_starts_with($dsn,'mysql:')||!function_exists('db')||db()!==$pdo)return false;
        try{
            $probe=new PDO($dsn,(string)($config['user']??''),(string)($config['pass']??''),
                [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>2]);
            return vp3_initiative_receipt_matches_v1($probe,$user,$claim,$value);
        }catch(Throwable){return false;}
    }
}

function vp3_initiative_receipt_matches_v1(PDO $pdo,array $user,array $claim,array $value):bool
{
    $uid=(int)$user['id'];
    $run=(int)$claim['run_id'];
    $action=(int)$claim['action']['id'];
    $attempt=(int)$claim['action']['attempt_count'];
    $key=agent_job_receipt_key_v1900($uid,$run,$action,"v1910-cloud-$run-$action-$attempt");
    $check=$pdo->prepare("SELECT rc.id FROM agent_workflow_receipts rc
        JOIN agent_workflow_runs r ON r.id=rc.run_id AND r.owner_user_id=rc.owner_user_id
        JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id AND a.id=rc.action_id
        WHERE rc.id=? AND rc.owner_user_id=? AND rc.run_id=? AND rc.action_id=? AND rc.receipt_key=?
          AND rc.attempt_no=? AND a.attempt_count=rc.attempt_no AND r.attempt_count=rc.attempt_no
          AND r.source_kind='agent_initiative' AND r.status='completed' AND a.status='completed'
          AND rc.status='completed' AND rc.executor='cloud'");
    $check->execute([(int)$value['receipt_id'],$uid,$run,$action,$key,$attempt]);
    return (int)$check->fetchColumn()===(int)$value['receipt_id'];
}

/**
 * Replay only the SQL save of an already computed plan or preparation.
 * Bindings, permissions, sources and the active lease are checked inside
 * each attempt. No model, transport or tool execution belongs here.
 */
function vp3_ob1_save_checked_v1(PDO $pdo,callable $write,bool $serializable,?callable $reconcile=null):array
{
    if($pdo->inTransaction())throw new RuntimeException('Assessment transaction already active.',409);
    $trace=method_exists('Vp3CloudProcessV1','decision');
    $retryUntil=hrtime(true)+2000000000;
    for($retry=0;;$retry++){
        if($serializable&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        $began=hrtime(true);
        $committing=false;
        $ownerAt=null;
        try{
            $value=$write($retry,$ownerAt);
            $committing=true;
            $at=hrtime(true);
            try{
                if(!$pdo->commit())throw new RuntimeException('Assessment commit was not confirmed.',503);
            }finally{if($trace)Vp3CloudProcessV1::duration('db.commit',$at);}
            if($trace)Vp3CloudProcessV1::decision('job','committed');
            return $value;
        }catch(Throwable $e){
            $rolledBack=false;
            try{
                if($pdo->inTransaction()){
                    $at=hrtime(true);
                    $rolledBack=$pdo->rollBack();
                    if($trace){
                        Vp3CloudProcessV1::duration('db.rollback',$at);
                        if($rolledBack)Vp3CloudProcessV1::decision('job','rollback');
                    }
                }
            }catch(Throwable){if(!$committing)throw $e;}
            $number=(int)($e->errorInfo[1]??0);
            $state=$e->errorInfo[0]??(string)$e->getCode();
            // InnoDB can roll the deadlock victim back before PHP regains control.
            $victim=$e instanceof PDOException&&($number===1213||($state==='40001'&&$number===0));
            $statementConflict=$e instanceof PDOException&&in_array($number,[1020,1205,3572],true);
            if($trace&&($victim||$statementConflict))Vp3CloudProcessV1::decision('job',
                $victim?'deadlock':($number===1205?'timeout':'conflict'));
            if($committing&&!$victim){
                if($trace&&$ownerAt!==null){
                    Vp3CloudProcessV1::duration('db.owner_hold',$ownerAt);
                    $ownerAt=null;
                }
                if($trace)Vp3CloudProcessV1::decision('job','ambiguous');
                try{
                    if($reconcile!==null&&$reconcile($value)){
                        if($trace)Vp3CloudProcessV1::decision('job','reconciled');
                        return $value;
                    }
                }catch(Throwable){} // Keep the original failure, never replay an ambiguous commit.
                throw $e;
            }
            // Never stack repeated long engine waits on the same lease.
            if($retry>=2||hrtime(true)>=$retryUntil||!($victim||($statementConflict&&$rolledBack))){
                if($trace&&$e instanceof PDOException)Vp3CloudProcessV1::decision('job','save_failed');
                throw $e;
            }
            if($trace)Vp3CloudProcessV1::decision('job','retry');
        }finally{
            if($trace){
                Vp3CloudProcessV1::duration('db.job_save',$began);
                if($ownerAt!==null)Vp3CloudProcessV1::duration('db.owner_hold',$ownerAt);
            }
        }
        usleep(random_int(10000,30000)*($retry+1));
    }
}

/** Find stale leases independently of the priority page. The job engine
 * locks and rechecks owner, status and expiry, and handles pauses and limits. */
function vp3_initiative_stale_ids_v1(PDO $pdo,int $uid,int $agent,array $binding):array
{
    if($pdo->inTransaction()||$uid<1||empty($binding['enabled']))return [];
    $scope=vp3_initiative_queue_scope_sql_v1($pdo);
    $stmt=$pdo->prepare("SELECT r.id,r.goal FROM agent_workflow_runs r WHERE $scope
        AND r.status='executing' AND r.lease_expires_at<UTC_TIMESTAMP() AND r.current_action_id IS NOT NULL
        ORDER BY r.lease_expires_at,r.id LIMIT 12");
    $stmt->execute([$uid,(string)$agent,(string)$binding['conversation_id'],$binding['revision']]);
    $ids=[];
    foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){
        $payload=json_decode((string)$row['goal'],true);
        if(($payload['binding']??null)===$binding)$ids[]=(int)$row['id'];
        if(count($ids)===4)break;
    }
    return $ids;
}
