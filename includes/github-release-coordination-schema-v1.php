<?php
declare(strict_types=1);
function vp3_github_linked_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT id,owner_user_id,agent_id,conversation_id,group_id,cloud_release_id,home_release_id,request_id,revision,state,report_enc,approval_stamp,approved_epoch,updated_epoch,expires_epoch,last_alert_stamp FROM agent_github_linked_plans_v1 WHERE 1=0');$pdo->query('SELECT release_id,evidence_json FROM homeserver_linked_release_evidence_v1 WHERE 1=0');return true;}catch(PDOException){return false;}
}
function vp3_github_linked_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new LogicException('Install linked release storage outside a transaction.');$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$owner=$mysql?'INT UNSIGNED':'INTEGER';$big=$mysql?'BIGINT UNSIGNED':'INTEGER';$text=$mysql?'MEDIUMTEXT':'TEXT';$suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_linked_plans_v1(id CHAR(32) PRIMARY KEY,owner_user_id $owner NOT NULL,agent_id $big NOT NULL,conversation_id $big NOT NULL,group_id CHAR(32) NOT NULL,cloud_release_id CHAR(32) NOT NULL,home_release_id $big NOT NULL,request_id CHAR(32) NOT NULL,revision CHAR(32) NOT NULL,state VARCHAR(32) NOT NULL,report_enc $text NOT NULL,approval_stamp CHAR(64) NOT NULL DEFAULT '',approved_epoch BIGINT NOT NULL DEFAULT 0,updated_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,last_alert_stamp CHAR(64) NOT NULL DEFAULT '',UNIQUE(owner_user_id,request_id),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)".$suffix);
    // Native catalog deletion withdraws a target at read time; keep no FK dependency on installer ordering.
    $pdo->exec("CREATE TABLE IF NOT EXISTS homeserver_linked_release_evidence_v1(release_id $big PRIMARY KEY,evidence_json $text NOT NULL)".$suffix);
    foreach(['github_linked_owner_v1'=>'owner_user_id,cloud_release_id,updated_epoch','github_linked_due_v1'=>'state,updated_epoch','github_linked_expiry_v1'=>'expires_epoch'] as $name=>$columns){
        if(!$mysql)$pdo->exec("CREATE INDEX IF NOT EXISTS $name ON agent_github_linked_plans_v1($columns)");
        else{$q=$pdo->query("SHOW INDEX FROM agent_github_linked_plans_v1 WHERE Key_name='$name'");$exists=$q->fetch();$q->closeCursor();if(!$exists)$pdo->exec("CREATE INDEX $name ON agent_github_linked_plans_v1($columns)");}
    }
    if(!vp3_github_linked_ready_v1($pdo))throw new RuntimeException('Linked release storage is unavailable.');
}
