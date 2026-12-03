<?php
declare(strict_types=1);
function vp3_github_releases_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT id,owner_user_id,agent_id,conversation_id,group_id,request_id,repository_id,grant_stamp,context_stamp,state,reason,revision,proof_enc,package_enc,proposal_enc,approved_epoch,lease_token,lease_until,created_epoch,updated_epoch,expires_epoch FROM agent_github_releases_v1 WHERE 1=0');return true;}catch(PDOException){return false;}
}
function vp3_github_releases_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new LogicException('Install release review storage outside a transaction.');$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$owner=$mysql?'INT UNSIGNED':'INTEGER';$big=$mysql?'BIGINT UNSIGNED':'INTEGER';$text=$mysql?'MEDIUMTEXT':'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_releases_v1(id CHAR(32) PRIMARY KEY,owner_user_id $owner NOT NULL,agent_id $big NOT NULL,conversation_id $big NOT NULL,group_id CHAR(32) NOT NULL,
        request_id CHAR(32) NOT NULL,repository_id $big NOT NULL,grant_stamp CHAR(64) NOT NULL,context_stamp CHAR(64) NOT NULL,state VARCHAR(24) NOT NULL,reason VARCHAR(40) NOT NULL DEFAULT '',revision CHAR(32) NOT NULL,
        proof_enc $text NOT NULL,package_enc $text NOT NULL,proposal_enc $text NOT NULL,approved_epoch BIGINT NOT NULL DEFAULT 0,lease_token CHAR(32) NOT NULL DEFAULT '',lease_until BIGINT NOT NULL DEFAULT 0,
        created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,UNIQUE(owner_user_id,request_id),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':''));
    if(!vp3_github_releases_ready_v1($pdo))throw new RuntimeException('GitHub release review storage could not be installed.');
}
