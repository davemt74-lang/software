<?php
declare(strict_types=1);

function vp3_github_repairs_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT id,owner_user_id,agent_id,conversation_id,watch_id,watch_revision,grant_stamp,evidence_revision,head_sha,base_sha,evidence_enc,state,reason,revision,events_json,publication_hash,verified_epoch,repair_number,repair_merged,repair_watch_id,repair_merged_epoch,created_epoch,updated_epoch FROM agent_github_repairs_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

/** Assignment receipts only; execution stays in the native Development queue. */
function vp3_github_repairs_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new LogicException('Install GitHub repair receipts outside a transaction.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $owner=$mysql?'INT UNSIGNED':'INTEGER';$big=$mysql?'BIGINT UNSIGNED':'INTEGER';$text=$mysql?'MEDIUMTEXT':'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_repairs_v1(
        id CHAR(32) PRIMARY KEY,owner_user_id $owner NOT NULL,agent_id $big NOT NULL,conversation_id $big NOT NULL,
        watch_id CHAR(32) NOT NULL,watch_revision CHAR(32) NOT NULL,grant_stamp CHAR(64) NOT NULL,
        evidence_revision CHAR(64) NOT NULL,head_sha CHAR(40) NOT NULL,base_sha CHAR(40) NOT NULL,
        evidence_enc $text NOT NULL,state VARCHAR(24) NOT NULL,reason VARCHAR(40) NOT NULL DEFAULT '',revision CHAR(32) NOT NULL,events_json TEXT NOT NULL,
        publication_hash CHAR(64) NOT NULL DEFAULT '',verified_epoch BIGINT NOT NULL DEFAULT 0,repair_number INTEGER NOT NULL DEFAULT 0,repair_merged SMALLINT NOT NULL DEFAULT 0,
        repair_watch_id CHAR(32) NOT NULL DEFAULT '',repair_merged_epoch BIGINT NOT NULL DEFAULT 0,
        created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,watch_id,evidence_revision),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':''));
    // Only this explicit migration may complete an earlier development checkpoint.
    foreach(['repair_watch_id'=>"CHAR(32) NOT NULL DEFAULT ''",'repair_merged_epoch'=>'BIGINT NOT NULL DEFAULT 0'] as $column=>$definition){
        try{$pdo->query('SELECT '.$column.' FROM agent_github_repairs_v1 WHERE 1=0');}
        catch(PDOException){$pdo->exec('ALTER TABLE agent_github_repairs_v1 ADD COLUMN '.$column.' '.$definition);}
    }
    if(!vp3_github_repairs_ready_v1($pdo))throw new RuntimeException('GitHub repair receipts could not be installed.');
}
