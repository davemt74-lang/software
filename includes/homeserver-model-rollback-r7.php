<?php
declare(strict_types=1);

/**
 * Offline migration only. Phase 4 Cloud can accept a cached inventory proof
 * even after both binaries were replaced. Protect that INSERT in the database
 * which survives the rollback. Never run DDL from a relay, startup or login.
 */
final class HomeServerModelRollbackR7
{
    private const NAME='vp3_hs_exact_model_r7';
    private const WRAP='CONCAT(\'{"_exact_model_r7":\',payload_json,\'}\')';

    private static function exposed(string $prefix=''): string
    {
        $op=$prefix.'operation';
        $json=$prefix.'payload_json';
        return "(($op IN ('agent.chat','chat') AND JSON_CONTAINS_PATH($json,'one','$.chat_model_v1'))
              OR ($op='agent.infer.local' AND JSON_CONTAINS_PATH($json,'one','$.execution_r7')))";
    }

    private static function body(): string
    {
        $predicate=self::exposed('NEW.');
        $wrap=str_replace('payload_json','NEW.payload_json',self::WRAP);
        return "BEGIN
            IF NEW.status='queued' AND NEW.operation IN ('agent.chat','chat','agent.infer.local') THEN
                IF $predicate THEN SET NEW.payload_json=$wrap; END IF;
            END IF;
        END";
    }

    private static function installed(PDO $pdo): bool
    {
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$pdo->inTransaction())
            throw new RuntimeException('An idle MySQL or MariaDB connection is required.');
        $q=$pdo->query("SELECT TRIGGER_NAME,ACTION_STATEMENT FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='homeserver_https_requests'
              AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='INSERT'");
        $rows=$q->fetchAll(PDO::FETCH_NUM);
        if(!$rows)return false;
        if(count($rows)!==1||$rows[0][0]!==self::NAME
            ||str_replace("\r\n","\n",$rows[0][1])!==str_replace("\r\n","\n",self::body()))
            throw new RuntimeException('A conflicting queue trigger requires review.');
        return true;
    }

    public static function install(PDO $pdo): int
    {
        // Install before backfilling, closing the race with late legacy writers.
        // Never drop existing triggers. Interrupted runs are safe to repeat.
        if(!self::installed($pdo)){
            $pdo->exec('CREATE TRIGGER '.self::NAME.' BEFORE INSERT ON homeserver_https_requests FOR EACH ROW '.self::body());
        }
        if(!self::installed($pdo))throw new RuntimeException('Queue guard was not verified.');
        return $pdo->exec('UPDATE homeserver_https_requests SET payload_json='.self::WRAP.
            " WHERE status='queued' AND operation IN ('agent.chat','chat','agent.infer.local') AND ".self::exposed());
    }

    public static function ready(PDO $pdo): bool
    {
        try{
            if(!self::installed($pdo))return false;
            // Delivered transient payloads may already have been scrubbed.
            // Wait for all live inference receipts, never requeue them.
            $open=$pdo->query("SELECT 1 FROM homeserver_https_requests
                WHERE operation IN ('agent.chat','chat','agent.infer.local')
                  AND ((status='delivered' AND expires_at>UTC_TIMESTAMP())
                    OR (status='queued' AND ".self::exposed().")) LIMIT 1");
            return $open->fetchColumn()===false;
        }catch(Throwable){
            return false;
        }
    }
}
