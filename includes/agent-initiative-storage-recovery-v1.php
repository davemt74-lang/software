<?php
declare(strict_types=1);

/**
 * Repeat only the SQL phase of planning. No model, transport or tool call
 * belongs in this callback. A lost connection during COMMIT is ambiguous.
 */
function vp3_ob1_save_checked_v1(PDO $pdo,callable $write,bool $serializable):array
{
    if($pdo->inTransaction())throw new RuntimeException('Assessment transaction already active.',409);
    for($retry=0;;$retry++){
        if($serializable&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        $committing=false;
        try{
            $value=$write($retry);
            $committing=true;
            if(!$pdo->commit())throw new RuntimeException('Assessment commit was not confirmed.',503);
            return $value;
        }catch(Throwable $e){
            $rolledBack=$pdo->inTransaction()&&$pdo->rollBack();
            if($retry>=2||!($e instanceof PDOException))throw $e;
            $number=(int)($e->errorInfo[1]??0);
            $state=$e->errorInfo[0]??(string)$e->getCode();
            // InnoDB can roll the deadlock victim back before PHP regains control.
            $victim=$number===1213||($state==='40001'&&$number===0);
            $statementConflict=in_array($number,[1020,1205,3572],true);
            if(!$victim&&(!$statementConflict||!$rolledBack||$committing))throw $e;
            usleep(random_int(10000,30000)*($retry+1));
        }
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
