<?php
declare(strict_types=1);

function vp3_github_retries_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT id,owner_user_id,agent_id,conversation_id,watch_id,watch_revision,grant_stamp,repository_id,run_id,source_attempt,review_revision,proof_enc,state,reason,revision,observed_attempt,dispatch_epoch,accepted_epoch,created_epoch,updated_epoch FROM agent_github_retries_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
function vp3_github_retries_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new LogicException('Install GitHub retry receipts outside a transaction.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$owner=$mysql?'INT UNSIGNED':'INTEGER';$big=$mysql?'BIGINT UNSIGNED':'INTEGER';$text=$mysql?'MEDIUMTEXT':'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_retries_v1(
        id CHAR(32) PRIMARY KEY,owner_user_id $owner NOT NULL,agent_id $big NOT NULL,conversation_id $big NOT NULL,
        watch_id CHAR(32) NOT NULL,watch_revision CHAR(32) NOT NULL,grant_stamp CHAR(64) NOT NULL,
        repository_id $big NOT NULL,run_id $big NOT NULL,source_attempt INTEGER NOT NULL,
        review_revision CHAR(64) NOT NULL,proof_enc $text NOT NULL,state VARCHAR(24) NOT NULL,reason VARCHAR(40) NOT NULL DEFAULT '',
        revision CHAR(32) NOT NULL,observed_attempt INTEGER NOT NULL DEFAULT 0,dispatch_epoch BIGINT NOT NULL DEFAULT 0,
        accepted_epoch BIGINT NOT NULL DEFAULT 0,created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        UNIQUE(repository_id,run_id,source_attempt),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':''));
    if(!vp3_github_retries_ready_v1($pdo))throw new RuntimeException('GitHub retry receipts could not be installed.');
}
