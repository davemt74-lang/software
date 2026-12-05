<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';

function vp3_desk_tasks_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_desk_tasks_v1');
}

function vp3_desk_task_handoffs_ready_v1(PDO $pdo): bool
{
    return schema_metadata_column_exists($pdo,'vp3_desk_tasks_v1','progress_state')
        && schema_metadata_column_exists($pdo,'vp3_desk_tasks_v1','progress_note');
}

function vp3_desk_task_history_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_desk_task_history_v1');
}

function vp3_desk_video_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_desk_video_deliveries_v1')
        && schema_metadata_table_exists($pdo,'vp3_desk_video_reviews_v1');
}

function vp3_desk_video_revisions_ready_v1(PDO $pdo): bool
{
    return vp3_desk_video_ready_v1($pdo) && vp3_desk_task_handoffs_ready_v1($pdo)
        && schema_metadata_table_exists($pdo,'vp3_desk_video_revision_tasks_v1')
        && schema_metadata_table_exists($pdo,'vp3_desk_video_revision_signals_v1');
}

function vp3_desk_video_review_work_ready_v1(PDO $pdo): bool
{
    return vp3_desk_video_revisions_ready_v1($pdo)
        && schema_metadata_table_exists($pdo,'vp3_desk_video_review_work_v1')
        && schema_metadata_table_exists($pdo,'vp3_desk_video_review_signals_v1');
}

/** A pending check stays lightweight on the shared video polling lane. */
function vp3_desk_video_review_chat_pending_v1(PDO $pdo,int $owner,int $agent,int $conversation): bool
{
    if ($agent!==0||!vp3_desk_video_review_work_ready_v1($pdo)) return false;
    $q=$pdo->prepare('SELECT 1 FROM vp3_desk_video_review_signals_v1
        WHERE recipient_id=? AND (conversation_id=? OR conversation_id=0) AND announced=0
        AND (delivered=0 OR message_id IS NOT NULL) LIMIT 1');
    $q->execute([$owner,$conversation]);
    return (bool)$q->fetchColumn();
}

function vp3_desk_video_review_chat_receipts_v1(PDO $pdo,int $owner,int $agent,int $conversation): bool
{
    if ($agent!==0||!vp3_desk_video_review_work_ready_v1($pdo)) return false;
    $q=$pdo->prepare('SELECT 1 FROM vp3_desk_video_review_signals_v1 a JOIN vp3_desk_video_deliveries_v1 d ON d.node_id=a.delivery_node_id
        WHERE a.recipient_id=? AND a.conversation_id=? AND a.delivered=1 AND a.message_id IS NOT NULL AND d.review_state=\'pending\' LIMIT 1');
    $q->execute([$owner,$conversation]);
    return (bool)$q->fetchColumn();
}

/** Cheap capability check: legacy and unrelated Phone Chat polls must not
 * load the full Desk service merely because its optional schema is installed. */
function vp3_desk_video_revision_chat_pending_v1(PDO $pdo,int $owner,int $agent,int $conversation): bool
{
    if (!vp3_desk_video_revisions_ready_v1($pdo)) return false;
    $q=$pdo->prepare('SELECT 1 FROM vp3_desk_video_revision_signals_v1
        WHERE recipient_id=? AND agent_id=? AND conversation_id=? AND announced=0
        AND (delivered=0 OR message_id IS NOT NULL) LIMIT 1');
    $q->execute([$owner,$agent,$conversation]);
    return (bool)$q->fetchColumn();
}

/** Explicit Database Upgrade only. Desk content is shared; layout belongs to a member. */
function vp3_desk_install_v1(PDO $pdo, string $tail): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_production_members_v1 (
        production_id CHAR(32) NOT NULL, user_id INT UNSIGNED NOT NULL,
        role VARCHAR(16) NOT NULL, revision INT NOT NULL, joined_epoch BIGINT NOT NULL,
        PRIMARY KEY(production_id,user_id),
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_nodes_v1 (
        id CHAR(32) PRIMARY KEY, production_id CHAR(32) NOT NULL, contributor_id INT UNSIGNED NOT NULL,
        kind VARCHAR(24) NOT NULL, source_id VARCHAR(190) NOT NULL, source_owner_id INT UNSIGNED NOT NULL,
        source_grant CHAR(64) NOT NULL, title VARCHAR(190) NOT NULL, note TEXT NOT NULL,
        payload_json TEXT NOT NULL, shared SMALLINT NOT NULL, folder_id CHAR(32) NULL,
        revision INT NOT NULL, deleted SMALLINT NOT NULL, created_epoch BIGINT NOT NULL, updated_epoch BIGINT NOT NULL,
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(contributor_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_edges_v1 (
        id CHAR(32) PRIMARY KEY, production_id CHAR(32) NOT NULL, contributor_id INT UNSIGNED NOT NULL,
        from_id CHAR(32) NOT NULL, to_id CHAR(32) NOT NULL, label VARCHAR(120) NOT NULL,
        revision INT NOT NULL, deleted SMALLINT NOT NULL, created_epoch BIGINT NOT NULL,
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(from_id) REFERENCES vp3_desk_nodes_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(to_id) REFERENCES vp3_desk_nodes_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_layouts_v1 (
        production_id CHAR(32) NOT NULL, user_id INT UNSIGNED NOT NULL, revision INT NOT NULL,
        layout_json TEXT NOT NULL, PRIMARY KEY(production_id,user_id),
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_operations_v1 (
        user_id INT UNSIGNED NOT NULL, operation_id CHAR(32) NOT NULL, production_id CHAR(32) NOT NULL,
        signature CHAR(64) NOT NULL, result_json TEXT NOT NULL, created_epoch BIGINT NOT NULL,
        PRIMARY KEY(user_id,operation_id),
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_activity_v1 (
        id CHAR(32) PRIMARY KEY, production_id CHAR(32) NOT NULL, user_id INT UNSIGNED NOT NULL,
        label VARCHAR(40) NOT NULL, target_id CHAR(32) NOT NULL, event_number BIGINT NOT NULL, created_epoch BIGINT NOT NULL,
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_task_history_v1 (
        event_id CHAR(32) PRIMARY KEY, note VARCHAR(1000) NOT NULL,
        FOREIGN KEY(event_id) REFERENCES vp3_desk_activity_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_email_checks_v1 (
        id CHAR(32) PRIMARY KEY, node_id CHAR(32) NOT NULL, owner_user_id INT UNSIGNED NOT NULL,
        node_revision INT NOT NULL, check_number BIGINT NOT NULL, request_hash CHAR(64) NOT NULL,
        state VARCHAR(24) NOT NULL, reason VARCHAR(40) NOT NULL,
        result_enc MEDIUMTEXT NOT NULL, next_page_enc TEXT NOT NULL,
        created_epoch BIGINT NOT NULL, finished_epoch BIGINT NOT NULL,
        FOREIGN KEY(node_id) REFERENCES vp3_desk_nodes_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_email_watch_v1 (
        node_id CHAR(32) PRIMARY KEY, enabled SMALLINT NOT NULL, next_epoch BIGINT NOT NULL,
        lease_id CHAR(32) NOT NULL, lease_until BIGINT NOT NULL,
        FOREIGN KEY(node_id) REFERENCES vp3_desk_nodes_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_tasks_v1 (
        node_id CHAR(32) PRIMARY KEY, assignee_id INT UNSIGNED NULL,
        due_epoch BIGINT NOT NULL, timezone VARCHAR(80) NOT NULL,
        reminder_epoch BIGINT NOT NULL, reminded_epoch BIGINT NOT NULL, completed_epoch BIGINT NOT NULL,
        progress_state VARCHAR(16) NOT NULL DEFAULT 'open', progress_note VARCHAR(1000) NOT NULL DEFAULT '',
        FOREIGN KEY(node_id) REFERENCES vp3_desk_nodes_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_video_deliveries_v1 (
        node_id CHAR(32) PRIMARY KEY, production_id CHAR(32) NOT NULL,
        source_owner_id INT UNSIGNED NOT NULL, project_id BIGINT UNSIGNED NOT NULL,
        story_id CHAR(32) NOT NULL, export_id CHAR(32) NOT NULL,
        asset_id BIGINT UNSIGNED NOT NULL, project_revision CHAR(64) NOT NULL,
        version_number INT NOT NULL, review_state VARCHAR(24) NOT NULL,
        reviewed_epoch BIGINT NOT NULL DEFAULT 0, created_epoch BIGINT NOT NULL,
        UNIQUE(production_id,source_owner_id,project_id,story_id,version_number),
        UNIQUE(production_id,source_owner_id,story_id,asset_id),
        FOREIGN KEY(node_id) REFERENCES vp3_desk_nodes_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_video_reviews_v1 (
        event_id CHAR(32) PRIMARY KEY, node_id CHAR(32) NOT NULL,
        reviewer_id INT UNSIGNED NOT NULL, decision VARCHAR(24) NOT NULL,
        note VARCHAR(1000) NOT NULL, created_epoch BIGINT NOT NULL,
        FOREIGN KEY(node_id) REFERENCES vp3_desk_video_deliveries_v1(node_id) ON DELETE CASCADE,
        FOREIGN KEY(event_id) REFERENCES vp3_desk_activity_v1(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_video_revision_tasks_v1 (
        task_id CHAR(32) PRIMARY KEY, request_node_id CHAR(32) NOT NULL, request_event_id CHAR(32) NOT NULL,
        submitted_node_id CHAR(32) NULL, approved_node_id CHAR(32) NULL,
        priority SMALLINT NOT NULL DEFAULT 5, repeat_days SMALLINT NOT NULL DEFAULT 0,
        acknowledged_epoch BIGINT NOT NULL DEFAULT 0,
        FOREIGN KEY(task_id) REFERENCES vp3_desk_tasks_v1(node_id) ON DELETE CASCADE,
        FOREIGN KEY(request_node_id) REFERENCES vp3_desk_video_deliveries_v1(node_id) ON DELETE CASCADE,
        FOREIGN KEY(request_event_id) REFERENCES vp3_desk_video_reviews_v1(event_id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_video_revision_signals_v1 (
        event_id CHAR(32) PRIMARY KEY, task_id CHAR(32) NOT NULL, request_event_id CHAR(32) NOT NULL,
        recipient_id INT UNSIGNED NOT NULL, agent_id INT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL,
        signal_kind VARCHAR(16) NOT NULL, message_id BIGINT UNSIGNED NULL,
        delivered SMALLINT NOT NULL DEFAULT 0, announced SMALLINT NOT NULL DEFAULT 0,
        created_epoch BIGINT NOT NULL,
        FOREIGN KEY(event_id) REFERENCES vp3_desk_activity_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(task_id) REFERENCES vp3_desk_video_revision_tasks_v1(task_id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_video_review_work_v1 (
        delivery_node_id CHAR(32) PRIMARY KEY, task_id CHAR(32) NULL UNIQUE,
        priority SMALLINT NOT NULL DEFAULT 5, repeat_days SMALLINT NOT NULL DEFAULT 0,
        decision_event_id CHAR(32) NULL,
        preview_checked SMALLINT NOT NULL DEFAULT 0, version_checked SMALLINT NOT NULL DEFAULT 0,
        destination_checked SMALLINT NOT NULL DEFAULT 0, destination_note VARCHAR(200) NOT NULL DEFAULT '',
        checklist_ready SMALLINT NOT NULL DEFAULT 0, checklist_epoch BIGINT NOT NULL DEFAULT 0,
        FOREIGN KEY(delivery_node_id) REFERENCES vp3_desk_video_deliveries_v1(node_id) ON DELETE CASCADE,
        FOREIGN KEY(task_id) REFERENCES vp3_desk_tasks_v1(node_id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_video_review_signals_v1 (
        event_id CHAR(32) PRIMARY KEY, delivery_node_id CHAR(32) NOT NULL,
        recipient_id INT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        signal_kind VARCHAR(16) NOT NULL, message_id BIGINT UNSIGNED NULL,
        delivered SMALLINT NOT NULL DEFAULT 0, announced SMALLINT NOT NULL DEFAULT 0,
        created_epoch BIGINT NOT NULL,
        FOREIGN KEY(event_id) REFERENCES vp3_desk_activity_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(delivery_node_id) REFERENCES vp3_desk_video_review_work_v1(delivery_node_id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_desk_delivery_receipts_v1 (
        id CHAR(32) PRIMARY KEY, delivery_node_id CHAR(32) NOT NULL, actor_id INT UNSIGNED NOT NULL,
        destination VARCHAR(200) NOT NULL, delivered_epoch BIGINT NOT NULL, recorded_epoch BIGINT NOT NULL,
        receipt_url VARCHAR(1000) NOT NULL,
        FOREIGN KEY(delivery_node_id) REFERENCES vp3_desk_video_deliveries_v1(node_id) ON DELETE CASCADE
    )".$tail);
    foreach (['priority'=>'SMALLINT NOT NULL DEFAULT 5','repeat_days'=>'SMALLINT NOT NULL DEFAULT 0','progress_state'=>"VARCHAR(16) NOT NULL DEFAULT 'open'",'progress_note'=>"VARCHAR(1000) NOT NULL DEFAULT ''"] as $column=>$definition) {
        if (!schema_metadata_column_exists($pdo,'vp3_desk_tasks_v1',$column)) {
            $pdo->exec("ALTER TABLE vp3_desk_tasks_v1 ADD COLUMN $column $definition");
        }
    }
    foreach ([
        ['vp3_desk_delivery_receipts_v1','idx_desk_receipt_cut_v1','delivery_node_id,recorded_epoch,id'],
        ['vp3_desk_nodes_v1','idx_desk_nodes_v1','production_id,deleted,created_epoch,id'],
        ['vp3_desk_activity_v1','idx_desk_activity_v1','production_id,event_number,id'],
        ['vp3_desk_activity_v1','idx_desk_task_history_v1','production_id,target_id,event_number'],
        ['vp3_desk_email_checks_v1','idx_desk_checks_v1','node_id,check_number,id'],
        ['vp3_desk_email_watch_v1','idx_desk_watch_v1','enabled,next_epoch'],
        ['vp3_desk_tasks_v1','idx_desk_task_reminders_v1','reminded_epoch,reminder_epoch,assignee_id'],
        ['vp3_desk_video_reviews_v1','idx_desk_video_reviews_v1','node_id,created_epoch,event_id'],
        ['vp3_desk_video_revision_tasks_v1','idx_desk_video_revision_request_v1','request_node_id'],
        ['vp3_desk_video_revision_signals_v1','idx_desk_video_revision_pending_v1','delivered,created_epoch,event_id'],
        ['vp3_desk_video_revision_signals_v1','idx_desk_video_revision_chat_v1','recipient_id,agent_id,conversation_id,delivered,announced'],
        ['vp3_desk_video_review_signals_v1','idx_desk_video_review_pending_v1','delivered,created_epoch,event_id'],
        ['vp3_desk_video_review_signals_v1','idx_desk_video_review_chat_v1','recipient_id,conversation_id,delivered,announced'],
    ] as [$table,$name,$columns]) {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') $pdo->exec("CREATE INDEX IF NOT EXISTS $name ON $table ($columns)");
        else {
            $q=$pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');
            $q->execute([$table,$name]);
            if (!$q->fetchColumn()) $pdo->exec("CREATE INDEX $name ON $table ($columns)");
        }
    }
}

function vp3_desk_ready_v1(PDO $pdo): bool
{
    try {
        foreach (['vp3_production_members_v1','vp3_desk_nodes_v1','vp3_desk_edges_v1','vp3_desk_layouts_v1',
            'vp3_desk_operations_v1','vp3_desk_activity_v1','vp3_desk_email_checks_v1','vp3_desk_email_watch_v1'] as $table) {
            $pdo->query('SELECT 1 FROM '.$table.' WHERE 1=0');
        }
        $pdo->query('SELECT check_number,request_hash FROM vp3_desk_email_checks_v1 WHERE 1=0');
        $pdo->query('SELECT event_number FROM vp3_desk_activity_v1 WHERE 1=0');
        return true;
    } catch (PDOException) { return false; }
}
