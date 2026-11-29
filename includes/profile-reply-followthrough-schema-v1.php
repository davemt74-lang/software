<?php
declare(strict_types=1);

const VP3_PROFILE_REPLY_FOLLOWTHROUGH_V1='vp3.profile-reply-followthrough.v1';

function vp3_profile_reply_followthrough_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT owner_user_id,reply_message_id,conversation_id,source_identity,state,revision,review_at_ms,changed_at_ms FROM profile_reply_followthrough_v1 WHERE 1=0');
        $pdo->query('SELECT owner_user_id,request_id,reply_message_id,conversation_id,request_hash,operation,result_revision,created_at_ms FROM profile_reply_followthrough_operations_v1 WHERE 1=0');
        return true;
    }catch(PDOException $error){
        if(in_array((string)$error->getCode(),['42S02','42S22'],true)||($error->errorInfo[1]??0)===1)return false;
        throw $error;
    }
}

/** Installation belongs to setup/upgrade; ordinary reads and reviews do no DDL. */
function vp3_profile_reply_followthrough_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Reply follow-through installation requires its own database upgrade.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec('CREATE TABLE IF NOT EXISTS profile_reply_followthrough_v1 (owner_user_id BIGINT NOT NULL,reply_message_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,source_identity CHAR(64) NOT NULL,state VARCHAR(16) NOT NULL,revision BIGINT NOT NULL,review_at_ms BIGINT NULL,changed_at_ms BIGINT NOT NULL,PRIMARY KEY(owner_user_id,reply_message_id))'.$suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS profile_reply_followthrough_operations_v1 (owner_user_id BIGINT NOT NULL,request_id CHAR(32) NOT NULL,reply_message_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,request_hash CHAR(64) NOT NULL,operation VARCHAR(16) NOT NULL,result_revision BIGINT NOT NULL,created_at_ms BIGINT NOT NULL,PRIMARY KEY(owner_user_id,request_id))'.$suffix);
    foreach([
        ['profile_reply_followthrough_v1','idx_profile_reply_review_due_v1','owner_user_id,state,review_at_ms,reply_message_id'],
        ['profile_reply_followthrough_v1','idx_profile_reply_review_conversation_v1','owner_user_id,conversation_id,reply_message_id'],
    ] as [$table,$name,$columns]){
        if($mysql){
            $q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1');
            $q->execute([$table,$name]);if(!$q->fetchColumn())$pdo->exec('CREATE INDEX '.$name.' ON '.$table.' ('.$columns.')');
        }else $pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON '.$table.' ('.$columns.')');
    }
}
