<?php
declare(strict_types=1);
function vp3_github_dependencies_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT group_id,owner_user_id,agent_id,conversation_id,grant_stamp,revision,review_revision,plan_enc,created_epoch,updated_epoch FROM chat_github_dependencies_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
function vp3_github_dependencies_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new LogicException('Install GitHub dependency plans outside a transaction.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$owner=$mysql?'INT UNSIGNED':'INTEGER';$big=$mysql?'BIGINT UNSIGNED':'INTEGER';$text=$mysql?'MEDIUMTEXT':'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_github_dependencies_v1(
        group_id CHAR(32) PRIMARY KEY,owner_user_id $owner NOT NULL,agent_id $big NOT NULL,conversation_id $big NOT NULL,
        grant_stamp CHAR(64) NOT NULL,revision CHAR(32) NOT NULL,review_revision CHAR(64) NOT NULL,plan_enc $text NOT NULL,
        created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':''));
    if(!vp3_github_dependencies_ready_v1($pdo))throw new RuntimeException('GitHub dependency plans could not be installed.');
}
