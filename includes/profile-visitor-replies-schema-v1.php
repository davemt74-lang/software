<?php
declare(strict_types=1);

const VP3_PROFILE_VISITOR_REPLIES_V1='vp3.profile-visitor-replies.v1';
const VP3_PROFILE_REPLY_EVIDENCE_V1='vp3.profile-reply-evidence.v1';

function vp3_profile_visitor_replies_ready_v1(PDO $pdo): bool
{
    try{
        foreach([
            'profile_visitor_reply_subscriptions_v1'=>'conversation_id,owner_user_id,profile_agent_id,profile_session_id,visitor_user_id,binding_hash,channel,email_enc,email_hash,status,revision,identity_revision,verified_at_ms,consent_version,email_answer_consent,owner_contact_consent,consented_at_ms,created_at_ms,updated_at_ms',
            'profile_visitor_reply_events_v1'=>'reply_message_id,conversation_id,owner_user_id,profile_agent_id,visitor_user_id,binding_hash,message_hash,saved_at_ms,channel,subscription_revision,notification_status,notification_id,browser_notification_id,queued_at_ms,sending_at_ms,sent_at_ms,failed_at_ms,viewed_at_ms,replied_at_ms,visitor_reply_message_id,failure_code',
            'profile_visitor_reply_tokens_v1'=>'id,token_hash,token_enc,kind,conversation_id,owner_user_id,reply_message_id,subscription_revision,identity_revision,visitor_user_id,auth_revision,binding_hash,source_credential_hash,email_hash,status,created_at_ms,expires_at_ms,used_at_ms,revoked_at_ms,sending_at_ms,sent_at_ms,failure_code',
            'profile_visitor_reply_grants_v1'=>'id,token_id,conversation_id,owner_user_id,profile_agent_id,profile_session_id,visitor_user_id,binding_hash,credential_hash,auth_revision,identity_revision,created_at_ms,expires_at_ms,revoked_at_ms',
            'profile_visitor_reply_operations_v1'=>'owner_user_id,request_id,conversation_id,operation,request_hash,created_at_ms',
            'profile_visitor_reply_limits_v1'=>'id',
        ] as $table=>$columns)$pdo->query('SELECT '.$columns.' FROM '.$table.' WHERE 1=0');
        return true;
    }catch(PDOException $error){
        if(in_array((string)$error->getCode(),['42S02','42S22'],true)||($error->errorInfo[1]??0)===1)return false;
        throw $error;
    }
}

/** Additive installation is never permitted inside an application transaction. */
function vp3_profile_visitor_replies_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Visitor reply installation requires its own database upgrade.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$long=$mysql?'LONGTEXT':'TEXT';
    $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $tables=[
        'profile_visitor_reply_subscriptions_v1'=>"conversation_id BIGINT PRIMARY KEY,owner_user_id BIGINT NOT NULL,profile_agent_id BIGINT NOT NULL,profile_session_id BIGINT NOT NULL,visitor_user_id BIGINT NOT NULL,binding_hash CHAR(64) NOT NULL,channel VARCHAR(12) NOT NULL,email_enc $long NULL,email_hash CHAR(64) NULL,status VARCHAR(24) NOT NULL,revision INTEGER NOT NULL,identity_revision INTEGER NOT NULL,verified_at_ms BIGINT NULL,consent_version VARCHAR(40) NOT NULL,email_answer_consent INTEGER NOT NULL,owner_contact_consent INTEGER NOT NULL,consented_at_ms BIGINT NOT NULL,created_at_ms BIGINT NOT NULL,updated_at_ms BIGINT NOT NULL",
        'profile_visitor_reply_events_v1'=>"reply_message_id BIGINT PRIMARY KEY,conversation_id BIGINT NOT NULL,owner_user_id BIGINT NOT NULL,profile_agent_id BIGINT NOT NULL,visitor_user_id BIGINT NOT NULL,binding_hash CHAR(64) NOT NULL,message_hash CHAR(64) NOT NULL,saved_at_ms BIGINT NOT NULL,channel VARCHAR(12) NULL,subscription_revision INTEGER NULL,notification_status VARCHAR(16) NOT NULL,notification_id BIGINT NULL,browser_notification_id BIGINT NULL,queued_at_ms BIGINT NULL,sending_at_ms BIGINT NULL,sent_at_ms BIGINT NULL,failed_at_ms BIGINT NULL,viewed_at_ms BIGINT NULL,replied_at_ms BIGINT NULL,visitor_reply_message_id BIGINT NULL,failure_code VARCHAR(48) NOT NULL DEFAULT ''",
        'profile_visitor_reply_tokens_v1'=>"id CHAR(32) PRIMARY KEY,token_hash CHAR(64) NOT NULL UNIQUE,token_enc $long NOT NULL,kind VARCHAR(12) NOT NULL,conversation_id BIGINT NOT NULL,owner_user_id BIGINT NOT NULL,reply_message_id BIGINT NULL,subscription_revision INTEGER NOT NULL,identity_revision INTEGER NOT NULL,visitor_user_id BIGINT NOT NULL,auth_revision CHAR(64) NOT NULL,binding_hash CHAR(64) NOT NULL,source_credential_hash CHAR(64) NOT NULL,email_hash CHAR(64) NULL,status VARCHAR(16) NOT NULL,created_at_ms BIGINT NOT NULL,expires_at_ms BIGINT NOT NULL,used_at_ms BIGINT NULL,revoked_at_ms BIGINT NULL,sending_at_ms BIGINT NULL,sent_at_ms BIGINT NULL,failure_code VARCHAR(48) NOT NULL DEFAULT '',UNIQUE(kind,reply_message_id)",
        'profile_visitor_reply_grants_v1'=>"id CHAR(32) PRIMARY KEY,token_id CHAR(32) NOT NULL UNIQUE,conversation_id BIGINT NOT NULL,owner_user_id BIGINT NOT NULL,profile_agent_id BIGINT NOT NULL,profile_session_id BIGINT NOT NULL,visitor_user_id BIGINT NOT NULL,binding_hash CHAR(64) NOT NULL,credential_hash CHAR(64) NOT NULL,auth_revision CHAR(64) NOT NULL,identity_revision INTEGER NOT NULL,created_at_ms BIGINT NOT NULL,expires_at_ms BIGINT NOT NULL,revoked_at_ms BIGINT NULL",
        'profile_visitor_reply_operations_v1'=>"owner_user_id BIGINT NOT NULL,request_id CHAR(32) NOT NULL,conversation_id BIGINT NOT NULL,operation VARCHAR(16) NOT NULL,request_hash CHAR(64) NOT NULL,created_at_ms BIGINT NOT NULL,PRIMARY KEY(owner_user_id,request_id)",
        'profile_visitor_reply_limits_v1'=>'id INTEGER PRIMARY KEY',
    ];
    foreach($tables as $table=>$ddl)$pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.' ('.$ddl.')'.$suffix);
    $pdo->exec(($mysql?'INSERT IGNORE':'INSERT OR IGNORE').' INTO profile_visitor_reply_limits_v1(id) VALUES(1)');
    foreach([
        ['profile_visitor_reply_events_v1','idx_profile_reply_owner_v1','owner_user_id,saved_at_ms,reply_message_id'],
        ['profile_visitor_reply_events_v1','idx_profile_reply_queue_v1','notification_status,queued_at_ms,reply_message_id'],
        ['profile_visitor_reply_events_v1','idx_profile_reply_conversation_v1','conversation_id,reply_message_id'],
        ['profile_visitor_reply_tokens_v1','idx_profile_reply_tokens_queue_v1','status,created_at_ms,id'],
        ['profile_visitor_reply_tokens_v1','idx_profile_reply_tokens_contact_v1','email_hash,created_at_ms'],
        ['profile_visitor_reply_tokens_v1','idx_profile_reply_tokens_budget_v1','kind,created_at_ms,id'],
        ['profile_visitor_reply_grants_v1','idx_profile_reply_grants_browser_v1','conversation_id,credential_hash,expires_at_ms'],
    ] as [$table,$name,$columns]){
        if($mysql){$q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1');$q->execute([$table,$name]);if(!$q->fetchColumn())$pdo->exec('CREATE INDEX '.$name.' ON '.$table.' ('.$columns.')');}
        else $pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON '.$table.' ('.$columns.')');
    }
}
