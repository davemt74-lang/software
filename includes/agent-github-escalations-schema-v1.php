<?php
declare(strict_types=1);

/** Installed by Database Upgrade; readers and workers never create call authority. */
function vp3_github_escalations_ready_v1(PDO $pdo):bool
{
    try{
        $pdo->query('SELECT watch_id,owner_user_id,revision,enabled,call_failure,call_conflict,call_changes_requested,call_checks_passed,call_merged,importance,min_priority,selected_agent_id,conversation_id,number_id,phone_revision,preferences_revision,destination_hash,line_binding,owner_fingerprint,grant_stamp,armed_watch_generation,consent_epoch,created_epoch,updated_epoch FROM agent_github_escalation_policies_v1 WHERE 1=0');
        $pdo->query('SELECT id,owner_user_id,watch_id,revision,head_sha,category,episode,work_key,grant_stamp,source_revision,watch_generation,state,priority,priority_rules_version,priority_reasons_json,first_observed_epoch,last_observed_epoch,resolved_epoch,acknowledged_epoch,snooze_until,created_epoch,updated_epoch FROM agent_github_incidents_v1 WHERE 1=0');
        $pdo->query('SELECT id,owner_user_id,watch_id,incident_id,work_key,revision,policy_revision,incident_revision,watch_revision,grant_stamp,head_sha,source_revision,authority_hash,selected_agent_id,conversation_id,number_id,phone_revision,preferences_revision,destination_hash,line_binding,owner_fingerprint,event_id,start_epoch,dial_deadline_epoch,end_epoch,max_duration_seconds,call_expires_epoch,state,reason,retry_until,call_chat_notice_state,call_chat_state,call_chat_message_id,call_chat_notice_epoch,call_chat_next_epoch,call_chat_reason,created_epoch,updated_epoch FROM phone_agent_github_call_requests_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}

function vp3_github_escalations_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new RuntimeException('Install GitHub owner calls outside a transaction.');
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if(!in_array($driver,['mysql','sqlite'],true))throw new RuntimeException('Unsupported GitHub escalation database.');
    $owner=$driver==='mysql'?'INT UNSIGNED':'INTEGER';
    $suffix=$driver==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_escalation_policies_v1(
        watch_id CHAR(32) PRIMARY KEY,owner_user_id $owner NOT NULL,revision CHAR(32) NOT NULL,
        enabled SMALLINT NOT NULL DEFAULT 0,
        call_failure SMALLINT NOT NULL DEFAULT 0,call_conflict SMALLINT NOT NULL DEFAULT 0,
        call_changes_requested SMALLINT NOT NULL DEFAULT 0,call_checks_passed SMALLINT NOT NULL DEFAULT 0,call_merged SMALLINT NOT NULL DEFAULT 0,
        importance VARCHAR(12) NOT NULL DEFAULT 'normal',min_priority INTEGER NOT NULL DEFAULT 80,
        selected_agent_id BIGINT NOT NULL DEFAULT 0,conversation_id BIGINT NOT NULL DEFAULT 0,number_id BIGINT NOT NULL DEFAULT 0,
        phone_revision BIGINT NOT NULL DEFAULT 0,preferences_revision BIGINT NOT NULL DEFAULT 0,
        destination_hash CHAR(64) NOT NULL DEFAULT '',line_binding CHAR(64) NOT NULL DEFAULT '',owner_fingerprint CHAR(64) NOT NULL DEFAULT '',
        grant_stamp CHAR(64) NOT NULL DEFAULT '',armed_watch_generation BIGINT NOT NULL DEFAULT 0,
        consent_epoch BIGINT NOT NULL DEFAULT 0,created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$suffix);
    $incidentIndex=$driver==='mysql'?', INDEX github_incident_watch_v1(owner_user_id,watch_id,category,episode), INDEX github_incident_pending_v1(state,snooze_until,owner_user_id)':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_incidents_v1(
        id CHAR(32) PRIMARY KEY,owner_user_id $owner NOT NULL,watch_id CHAR(32) NOT NULL,revision CHAR(32) NOT NULL,
        head_sha VARCHAR(64) NOT NULL,category VARCHAR(24) NOT NULL,episode BIGINT NOT NULL,work_key CHAR(64) NOT NULL,
        grant_stamp CHAR(64) NOT NULL,source_revision CHAR(64) NOT NULL,watch_generation BIGINT NOT NULL DEFAULT 0,
        state VARCHAR(16) NOT NULL,priority INTEGER NOT NULL,priority_rules_version INTEGER NOT NULL DEFAULT 1,priority_reasons_json TEXT NOT NULL,
        first_observed_epoch BIGINT NOT NULL,last_observed_epoch BIGINT NOT NULL,resolved_epoch BIGINT NOT NULL DEFAULT 0,
        acknowledged_epoch BIGINT NOT NULL DEFAULT 0,snooze_until BIGINT NOT NULL DEFAULT 0,
        created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,work_key),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
        $incidentIndex
    )".$suffix);
    // Native receipts must survive watch removal, policy withdrawal and source supersession.
    // Only deleting the account cascades; there is deliberately no watch/policy foreign key.
    $requestIndex=$driver==='mysql'?', INDEX github_call_incident_v1(owner_user_id,incident_id), INDEX github_call_notice_v1(call_chat_state,call_chat_next_epoch), INDEX github_call_expiry_v1(state,dial_deadline_epoch)':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_agent_github_call_requests_v1(
        id CHAR(32) PRIMARY KEY,owner_user_id $owner NOT NULL,watch_id CHAR(32) NOT NULL,incident_id CHAR(32) NOT NULL,work_key CHAR(64) NOT NULL,revision CHAR(32) NOT NULL,
        policy_revision CHAR(32) NOT NULL,incident_revision CHAR(32) NOT NULL,watch_revision CHAR(32) NOT NULL,
        grant_stamp CHAR(64) NOT NULL,head_sha VARCHAR(64) NOT NULL,source_revision CHAR(64) NOT NULL,authority_hash CHAR(64) NOT NULL,
        selected_agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,number_id BIGINT NOT NULL,
        phone_revision BIGINT NOT NULL,preferences_revision BIGINT NOT NULL,destination_hash CHAR(64) NOT NULL,line_binding CHAR(64) NOT NULL,owner_fingerprint CHAR(64) NOT NULL,
        event_id BIGINT NULL DEFAULT NULL,start_epoch BIGINT NOT NULL DEFAULT 0,dial_deadline_epoch BIGINT NOT NULL DEFAULT 0,end_epoch BIGINT NOT NULL DEFAULT 0,
        max_duration_seconds INTEGER NOT NULL DEFAULT 0,call_expires_epoch BIGINT NOT NULL DEFAULT 0,
        state VARCHAR(20) NOT NULL,reason VARCHAR(48) NOT NULL DEFAULT '',retry_until BIGINT NOT NULL DEFAULT 0,
        call_chat_notice_state VARCHAR(20) NOT NULL DEFAULT '',call_chat_state VARCHAR(16) NOT NULL DEFAULT 'pending',call_chat_message_id BIGINT NULL DEFAULT NULL,
        call_chat_notice_epoch BIGINT NOT NULL DEFAULT 0,call_chat_next_epoch BIGINT NOT NULL DEFAULT 0,call_chat_reason VARCHAR(48) NOT NULL DEFAULT '',
        created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,work_key),UNIQUE(owner_user_id,event_id,start_epoch),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
        $requestIndex
    )".$suffix);
    if($driver==='sqlite'){
        foreach([
            'github_incident_watch_v1'=>'agent_github_incidents_v1(owner_user_id,watch_id,category,episode)',
            'github_incident_pending_v1'=>'agent_github_incidents_v1(state,snooze_until,owner_user_id)',
            'github_call_incident_v1'=>'phone_agent_github_call_requests_v1(owner_user_id,incident_id)',
            'github_call_notice_v1'=>'phone_agent_github_call_requests_v1(call_chat_state,call_chat_next_epoch)',
            'github_call_expiry_v1'=>'phone_agent_github_call_requests_v1(state,dial_deadline_epoch)',
        ] as $name=>$table)$pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON '.$table);
    }
    if(!vp3_github_escalations_ready_v1($pdo))throw new RuntimeException('GitHub owner calls could not be installed.');
}
