<?php
declare(strict_types=1);

/** Durable GitHub monitoring is installed by Database Upgrade, never by a request or worker. */
function vp3_github_watches_ready_v1(PDO $pdo):bool
{
    try{
        $pdo->query('SELECT id,owner_user_id,repository_id,installation_id,number,status,revision,grant_stamp,record_enc,evidence_revision,last_success_epoch,next_due_epoch,retry_until,lease_token,lease_until,wake_generation,reason,created_epoch,updated_epoch FROM agent_github_watches_v1 WHERE 1=0');
        $pdo->query('SELECT id,last_started_epoch,last_finished_epoch,last_success_epoch,last_error_epoch FROM agent_github_watch_worker_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}

function vp3_github_watches_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new RuntimeException('Install GitHub watches outside a transaction.');
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if(!in_array($driver,['mysql','sqlite'],true))throw new RuntimeException('Unsupported GitHub watch database.');
    $owner=$driver==='mysql'?'INT UNSIGNED':'INTEGER';
    $big=$driver==='mysql'?'BIGINT UNSIGNED':'INTEGER';
    $text=$driver==='mysql'?'MEDIUMTEXT':'TEXT';
    $suffix=$driver==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $index=$driver==='mysql'?', INDEX github_watch_due_v1(status,next_due_epoch,lease_until), INDEX github_watch_repository_v1(installation_id,repository_id,number)':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_watches_v1(
        id CHAR(32) PRIMARY KEY,
        owner_user_id $owner NOT NULL,
        repository_id $big NOT NULL,
        installation_id $big NOT NULL,
        number INTEGER NOT NULL,
        status VARCHAR(16) NOT NULL,
        revision CHAR(32) NOT NULL,
        grant_stamp CHAR(64) NOT NULL,
        record_enc $text NOT NULL,
        evidence_revision CHAR(64) NOT NULL DEFAULT '',
        last_success_epoch BIGINT NOT NULL DEFAULT 0,
        next_due_epoch BIGINT NOT NULL DEFAULT 0,
        retry_until BIGINT NOT NULL DEFAULT 0,
        lease_token CHAR(32) NOT NULL DEFAULT '',
        lease_until BIGINT NOT NULL DEFAULT 0,
        wake_generation BIGINT NOT NULL DEFAULT 0,
        reason VARCHAR(40) NOT NULL DEFAULT '',
        created_epoch BIGINT NOT NULL,
        updated_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,repository_id,number),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
        $index
    )".$suffix);
    if($driver==='sqlite'){
        $pdo->exec('CREATE INDEX IF NOT EXISTS github_watch_due_v1 ON agent_github_watches_v1(status,next_due_epoch,lease_until)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS github_watch_repository_v1 ON agent_github_watches_v1(installation_id,repository_id,number)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_watch_worker_v1(
        id SMALLINT PRIMARY KEY,
        last_started_epoch BIGINT NOT NULL DEFAULT 0,
        last_finished_epoch BIGINT NOT NULL DEFAULT 0,
        last_success_epoch BIGINT NOT NULL DEFAULT 0,
        last_error_epoch BIGINT NOT NULL DEFAULT 0
    )".$suffix);
    $sql='INSERT INTO agent_github_watch_worker_v1(id) VALUES(1) '.($driver==='sqlite'?'ON CONFLICT(id) DO NOTHING':'ON DUPLICATE KEY UPDATE id=id');
    $pdo->exec($sql);
    if(!vp3_github_watches_ready_v1($pdo))throw new RuntimeException('GitHub watches could not be installed.');
}
