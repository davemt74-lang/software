<?php
declare(strict_types=1);

/** Read paths never install durable Chat bindings or request receipts. */
function vp3_chat_github_watches_ready_v1(PDO $pdo):bool
{
    try{
        $pdo->query('SELECT owner_user_id,request_id,agent_id,conversation_id,fingerprint,state,reason,lease_token,lease_until,group_id,created_epoch,updated_epoch,completed_epoch FROM chat_github_watch_requests_v1 WHERE 1=0');
        $pdo->query('SELECT id,owner_user_id,agent_id,conversation_id,source_group_id,source_revision,request_id,message_id,member_count,delivered_version,projection_revision,delivery_state,delivery_reason,attempts,next_attempt_epoch,last_success_epoch,created_epoch,updated_epoch FROM chat_github_watch_groups_v1 WHERE 1=0');
        $pdo->query('SELECT group_id,position,owner_user_id,source_label,watch_id,repository_id,installation_id,number,created_watch,target_generation,applied_generation FROM chat_github_watch_members_v1 WHERE 1=0');
        $pdo->query('SELECT generation,watch_id,owner_user_id,cursor_group_id,pending,next_attempt_epoch,created_epoch,updated_epoch FROM chat_github_watch_outbox_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}

function vp3_chat_github_watches_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new LogicException('Install GitHub Chat bindings outside a transaction.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    if(!$mysql&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')throw new LogicException('Unsupported GitHub Chat database.');
    $owner=$mysql?'INT UNSIGNED':'INTEGER';$big=$mysql?'BIGINT UNSIGNED':'INTEGER';
    $tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_github_watch_requests_v1 (
        owner_user_id $owner NOT NULL, request_id CHAR(32) NOT NULL,
        agent_id BIGINT NOT NULL, conversation_id $big NOT NULL,
        fingerprint CHAR(64) NOT NULL DEFAULT '', state VARCHAR(16) NOT NULL,
        reason VARCHAR(40) NOT NULL DEFAULT '', lease_token CHAR(32) NOT NULL DEFAULT '',
        lease_until BIGINT NOT NULL DEFAULT 0, group_id CHAR(32) NULL,
        created_epoch BIGINT NOT NULL, updated_epoch BIGINT NOT NULL,
        completed_epoch BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY(owner_user_id,request_id),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_github_watch_groups_v1 (
        id CHAR(32) NOT NULL PRIMARY KEY, owner_user_id $owner NOT NULL,
        agent_id BIGINT NOT NULL, conversation_id $big NOT NULL,
        source_group_id CHAR(32) NOT NULL, source_revision CHAR(64) NOT NULL,
        request_id CHAR(32) NOT NULL, message_id $big NOT NULL, member_count INTEGER NOT NULL,
        delivered_version BIGINT NOT NULL DEFAULT 0, projection_revision CHAR(64) NOT NULL DEFAULT '',
        delivery_state VARCHAR(16) NOT NULL DEFAULT 'pending', delivery_reason VARCHAR(40) NOT NULL DEFAULT '',
        attempts INTEGER NOT NULL DEFAULT 0, next_attempt_epoch BIGINT NOT NULL DEFAULT 0,
        last_success_epoch BIGINT NOT NULL DEFAULT 0, created_epoch BIGINT NOT NULL, updated_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,request_id), UNIQUE(message_id),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_github_watch_members_v1 (
        group_id CHAR(32) NOT NULL, position INTEGER NOT NULL, owner_user_id $owner NOT NULL,
        source_label VARCHAR(8) NOT NULL, watch_id CHAR(32) NOT NULL,
        repository_id $big NOT NULL, installation_id $big NOT NULL, number INTEGER NOT NULL,
        created_watch SMALLINT NOT NULL DEFAULT 0, target_generation BIGINT NOT NULL DEFAULT 0,
        applied_generation BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY(group_id,position), UNIQUE(group_id,watch_id),
        FOREIGN KEY(group_id) REFERENCES chat_github_watch_groups_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
    $auto=$mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    // Explicit SQLite AUTOINCREMENT prevents a deleted latest generation being reused.
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_github_watch_outbox_v1 (
        generation $auto, watch_id CHAR(32) NOT NULL UNIQUE, owner_user_id $owner NOT NULL,
        cursor_group_id CHAR(32) NOT NULL DEFAULT '', pending SMALLINT NOT NULL DEFAULT 1,
        next_attempt_epoch BIGINT NOT NULL DEFAULT 0, created_epoch BIGINT NOT NULL, updated_epoch BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
    $indexes=[
        ['chat_github_watch_groups_v1','github_chat_groups_scope_v1','owner_user_id,agent_id,conversation_id,id'],
        ['chat_github_watch_groups_v1','github_chat_groups_due_v1','delivery_state,next_attempt_epoch,id'],
        ['chat_github_watch_members_v1','github_chat_members_watch_v1','watch_id,group_id'],
        ['chat_github_watch_members_v1','github_chat_members_source_v1','owner_user_id,repository_id,number'],
        ['chat_github_watch_outbox_v1','github_chat_outbox_due_v1','pending,next_attempt_epoch,generation'],
    ];
    foreach($indexes as [$table,$name,$columns]){
        if(!$mysql)$pdo->exec("CREATE INDEX IF NOT EXISTS $name ON $table($columns)");
        elseif(!$pdo->query("SHOW INDEX FROM $table WHERE Key_name='$name'")->fetch())$pdo->exec("CREATE INDEX $name ON $table($columns)");
    }
    if(!vp3_chat_github_watches_ready_v1($pdo))throw new RuntimeException('GitHub Chat binding installation is incomplete.');
}
