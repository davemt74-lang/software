<?php
declare(strict_types=1);
function vp3_github_ci_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT owner_user_id,watch_id,grant_stamp,watch_revision,report_enc,requested_epoch,refreshed_epoch,reason FROM agent_github_ci_insights_v1 WHERE 1=0');return true;}catch(PDOException){return false;}
}
function vp3_github_ci_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new LogicException('Install CI snapshots outside a transaction.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$owner=$mysql?'INT UNSIGNED':'INTEGER';$text=$mysql?'MEDIUMTEXT':'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_ci_insights_v1(owner_user_id $owner NOT NULL,watch_id CHAR(32) NOT NULL,
        grant_stamp CHAR(64) NOT NULL,watch_revision CHAR(32) NOT NULL,report_enc $text NOT NULL,
        requested_epoch BIGINT NOT NULL DEFAULT 0,refreshed_epoch BIGINT NOT NULL DEFAULT 0,reason VARCHAR(40) NOT NULL DEFAULT '',
        PRIMARY KEY(owner_user_id,watch_id),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':''));
    if(!vp3_github_ci_ready_v1($pdo))throw new RuntimeException('CI insight storage could not be installed.');
}
