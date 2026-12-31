<?php
declare(strict_types=1);
require_once __DIR__.'/request-performance.php';

/**
 * Presence is advisory. Avoid the owner FK check of an INSERT ... ON
 * DUPLICATE KEY UPDATE on every poll. Refresh the existing row at most once
 * every five seconds unless the page changes. The online window is 15s.
 */
function vp3_team_poll_touch_v1(PDO $pdo,int $uid,string $page,string $context):bool
{
    if($pdo->inTransaction())return false;
    $began=hrtime(true);
    try{
        return request_performance_poll_transaction_v1($pdo,static function()use($pdo,$uid,$page,$context):bool{
            $q=$pdo->prepare('UPDATE team_user_presence SET page_key=?,context_label=?,last_seen_at=NOW()
                WHERE user_id=? AND (last_seen_at<=NOW()-INTERVAL 5 SECOND OR page_key<>? OR context_label<>?)');
            $q->execute([$page,$context,$uid,$page,$context]);
            if($q->rowCount())return true;
            $exists=$pdo->prepare('SELECT 1 FROM team_user_presence WHERE user_id=?');
            $exists->execute([$uid]);
            if($exists->fetchColumn())return true;

            // New account only. A busy owner yields to a later poll.
            $pdo->beginTransaction();
            try{
                if(!request_performance_poll_owner_v1($pdo,$uid,true)){
                    $pdo->rollBack();
                    return false;
                }
                $pdo->prepare('INSERT INTO team_user_presence(user_id,page_key,context_label,last_seen_at)
                    VALUES (?,?,?,NOW()) ON DUPLICATE KEY UPDATE last_seen_at=NOW()')->execute([$uid,$page,$context]);
                $pdo->commit();
                return true;
            }catch(Throwable $error){
                if($pdo->inTransaction())$pdo->rollBack();
                throw $error;
            }
        });
    }catch(PDOException $error){
        if(!request_performance_poll_busy_v1($error))throw $error;
        if(method_exists('Vp3CloudProcessV1','decision'))Vp3CloudProcessV1::decision('job','busy');
        return false;
    }finally{
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('db.team_write',$began);
    }
}
