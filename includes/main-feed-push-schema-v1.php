<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';

/** One cursor per explicitly subscribed browser. Message content stays in Chat. */
function vp3_main_push_install_v1(PDO $pdo):void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_main_push_v1 (
        installation CHAR(32) PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL,
        session_hash CHAR(64) NOT NULL, owner_hash CHAR(64) NOT NULL,
        endpoint_hash CHAR(64) NOT NULL UNIQUE, key_id CHAR(64) NOT NULL,
        subscription_cipher TEXT NOT NULL, agent_id BIGINT UNSIGNED NOT NULL,
        conversation_id BIGINT UNSIGNED NOT NULL, cursor_id BIGINT UNSIGNED NOT NULL,
        test_at BIGINT NOT NULL DEFAULT 0, test_pending SMALLINT NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL, next_at BIGINT NOT NULL DEFAULT 0,
        attempts SMALLINT NOT NULL DEFAULT 0, last_event CHAR(32) NULL, proof_hash CHAR(64) NULL,
        last_result VARCHAR(32) NOT NULL DEFAULT 'subscribed', observed_at BIGINT NOT NULL DEFAULT 0,
        post_epoch BIGINT NOT NULL DEFAULT 0, attempt_epoch BIGINT NOT NULL DEFAULT 0, accepted_epoch BIGINT NOT NULL DEFAULT 0,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE"
        .($mysql?", INDEX main_push_due(next_at,installation), INDEX main_push_session(session_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin":')'));
    foreach (['post_epoch','attempt_epoch','accepted_epoch'] as $column) {
        if (!schema_metadata_column_exists($pdo,'vp3_main_push_v1',$column)) {
            $pdo->exec("ALTER TABLE vp3_main_push_v1 ADD COLUMN $column BIGINT NOT NULL DEFAULT 0");
        }
    }
    schema_metadata_ensure_index($pdo,'vp3_main_push_v1','main_push_owner',['owner_user_id','conversation_id','attempt_epoch']);
    if(!schema_metadata_column_exists($pdo,'vp3_main_push_v1','allow_preview')){
        $pdo->exec("ALTER TABLE vp3_main_push_v1 ADD COLUMN allow_preview SMALLINT NOT NULL DEFAULT 0");
    }
    // Only opaque references and timestamps. No copies of personal content, endpoints or credentials.
    $engine=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_main_pending_v2 (
        installation CHAR(32) NOT NULL, kind VARCHAR(50) NOT NULL, source_ref VARCHAR(64) NOT NULL,
        created_epoch BIGINT NOT NULL, PRIMARY KEY (installation,kind,source_ref),
        FOREIGN KEY (installation) REFERENCES vp3_main_push_v1(installation) ON DELETE CASCADE
    )".$engine);
    schema_metadata_ensure_index($pdo,'vp3_main_pending_v2','main_pending_time',['installation','created_epoch']);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_main_receipts_v2 (
        event_ref CHAR(32) PRIMARY KEY, installation CHAR(32) NOT NULL, proof_hash CHAR(64) NULL,
        category VARCHAR(50) NOT NULL, post_epoch BIGINT NOT NULL, attempt_epoch BIGINT NOT NULL,
        accepted_epoch BIGINT NOT NULL DEFAULT 0, observed_epoch BIGINT NOT NULL DEFAULT 0,
        outcome VARCHAR(24) NOT NULL DEFAULT 'uncertain',
        FOREIGN KEY (installation) REFERENCES vp3_main_push_v1(installation) ON DELETE CASCADE
    )".$engine);
    foreach(['source_ref'=>'VARCHAR(64) NULL','message_id'=>'BIGINT NOT NULL DEFAULT 0','open_hash'=>'CHAR(64) NULL','opened_epoch'=>'BIGINT NOT NULL DEFAULT 0'] as $column=>$type){
        if(!schema_metadata_column_exists($pdo,'vp3_main_receipts_v2',$column)){
            $pdo->exec("ALTER TABLE vp3_main_receipts_v2 ADD COLUMN $column $type");
        }
    }
    schema_metadata_ensure_index($pdo,'vp3_main_receipts_v2','main_receipt_source',['installation','category','source_ref','attempt_epoch']);
    schema_metadata_ensure_index($pdo,'vp3_main_receipts_v2','main_receipt_message',['message_id','installation','attempt_epoch']);
    schema_metadata_ensure_index($pdo,'vp3_main_receipts_v2','main_history',['installation','attempt_epoch']);
    schema_metadata_ensure_index($pdo,'vp3_main_receipts_v2','main_prune',['attempt_epoch']);
    if(!schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','delivery_code'))
        $pdo->exec("ALTER TABLE vp3_main_receipts_v2 ADD COLUMN delivery_code VARCHAR(64) NULL");
    // One idempotent decision for each source and receiving grant. No message text,
    // endpoints, device tokens or notification payloads are copied here.
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_alert_targets_v4 (
        owner_user_id INT UNSIGNED NOT NULL, channel VARCHAR(8) NOT NULL,
        destination CHAR(32) NOT NULL, grant_ref CHAR(32) NOT NULL,
        kind VARCHAR(50) NOT NULL, source_ref VARCHAR(64) NOT NULL,
        created_epoch BIGINT NOT NULL, checked_epoch BIGINT NOT NULL DEFAULT 0,
        next_epoch BIGINT NOT NULL DEFAULT 0, reason VARCHAR(48) NOT NULL,
        PRIMARY KEY(owner_user_id,channel,destination,grant_ref,kind,source_ref),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$engine);
    schema_metadata_ensure_index($pdo,'vp3_alert_targets_v4','alert_due',['next_epoch','created_epoch']);
    schema_metadata_ensure_index($pdo,'vp3_alert_targets_v4','alert_history',['owner_user_id','channel','destination','created_epoch']);
    schema_metadata_ensure_index($pdo,'vp3_alert_targets_v4','alert_prune',['created_epoch']);
}
