<?php
declare(strict_types=1);

require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/conversation-images-schema-v1.php';

/** Permission and provenance records only; Image Specialist remains the execution queue. */
function vp3_coding_canvas_images_schema_v1(PDO $pdo): void
{
    vp3_conversation_images_install_v1($pdo);
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $options=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvas_image_permissions_v1 (
        canvas_id CHAR(36) PRIMARY KEY,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,
        settings_version BIGINT NOT NULL DEFAULT 1,grant_generation BIGINT NOT NULL DEFAULT 1,reuse_version BIGINT NOT NULL DEFAULT 0,
        enabled INTEGER NOT NULL DEFAULT 0,phone_enabled INTEGER NOT NULL DEFAULT 0,edit_enabled INTEGER NOT NULL DEFAULT 0,daily_limit INTEGER NOT NULL DEFAULT 5,
        automatic_triggers_json TEXT NULL,timer_interval_seconds INTEGER NOT NULL DEFAULT 900,
        revision INTEGER NOT NULL,source_hash CHAR(64) NOT NULL,updated_at VARCHAR(32) NOT NULL,
        FOREIGN KEY(canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE)".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvas_image_requests_v1 (
        request_key CHAR(64) PRIMARY KEY,canvas_id CHAR(36) NOT NULL,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL,revision INTEGER NOT NULL,source_hash CHAR(64) NOT NULL,grant_generation BIGINT NOT NULL,
        request_id CHAR(36) NOT NULL,generation_id CHAR(36) NOT NULL UNIQUE,plan_hash CHAR(64) NOT NULL,
        trigger_kind VARCHAR(16) NOT NULL DEFAULT 'manual',event_key_hash CHAR(64) NULL,
        actor_json TEXT NULL,reference_json TEXT NULL,output_asset_id BIGINT NULL,output_hash CHAR(64) NULL,created_at VARCHAR(32) NOT NULL,
        FOREIGN KEY(canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE)".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvas_image_reuse_v1 (
        canvas_id CHAR(36) NOT NULL,revision INTEGER NOT NULL,generation_id CHAR(36) NOT NULL,
        owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,source_hash CHAR(64) NOT NULL,
        output_asset_id BIGINT NOT NULL,output_hash CHAR(64) NOT NULL,grant_id CHAR(64) NOT NULL DEFAULT '',created_at VARCHAR(32) NOT NULL,
        PRIMARY KEY(canvas_id,revision,generation_id),
        FOREIGN KEY(canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE)".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvas_image_selections_v1 (
        canvas_id CHAR(36) NOT NULL,revision INTEGER NOT NULL,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL,source_hash CHAR(64) NOT NULL,selection_version BIGINT NOT NULL,selections_json TEXT NOT NULL,
        PRIMARY KEY(canvas_id,revision),FOREIGN KEY(canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE)".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvas_image_selection_ops_v1 (
        operation_key CHAR(64) PRIMARY KEY,canvas_id CHAR(36) NOT NULL,revision INTEGER NOT NULL,plan_hash CHAR(64) NOT NULL,
        committed_version BIGINT NOT NULL,created_at VARCHAR(32) NOT NULL,
        FOREIGN KEY(canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE)".$options);
    foreach([
        'vp3_coding_canvas_image_permissions_v1'=>['automatic_triggers_json'=>'TEXT NULL','timer_interval_seconds'=>'INTEGER NOT NULL DEFAULT 900','edit_enabled'=>'INTEGER NOT NULL DEFAULT 0','reuse_version'=>'BIGINT NOT NULL DEFAULT 0'],
        'vp3_coding_canvas_image_requests_v1'=>['trigger_kind'=>"VARCHAR(16) NOT NULL DEFAULT 'manual'",'event_key_hash'=>'CHAR(64) NULL','reference_json'=>'TEXT NULL'],
        'vp3_coding_canvas_image_reuse_v1'=>['grant_id'=>"CHAR(64) NOT NULL DEFAULT ''"],
        'vp3_coding_canvas_image_selections_v1'=>['selection_version'=>'BIGINT NOT NULL DEFAULT 0','selections_json'=>'TEXT NULL'],
        'vp3_coding_canvas_image_selection_ops_v1'=>['plan_hash'=>"CHAR(64) NOT NULL DEFAULT ''",'committed_version'=>'BIGINT NOT NULL DEFAULT 0'],
    ] as $table=>$columns)foreach($columns as $column=>$type){
        if(schema_metadata_column_exists($pdo,$table,$column))continue;
        try{$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$type);}
        catch(PDOException $error){if(!schema_metadata_column_exists($pdo,$table,$column))throw $error;}
    }
    $pdo->exec("UPDATE vp3_coding_canvas_image_selections_v1 SET selections_json='{}' WHERE selections_json IS NULL");
    foreach($pdo->query("SELECT canvas_id,revision,generation_id FROM vp3_coding_canvas_image_reuse_v1 WHERE grant_id=''")->fetchAll(PDO::FETCH_ASSOC) as $row){
        $pdo->prepare("UPDATE vp3_coding_canvas_image_reuse_v1 SET grant_id=? WHERE canvas_id=? AND revision=? AND generation_id=? AND grant_id=''")
            ->execute([bin2hex(random_bytes(32)),$row['canvas_id'],$row['revision'],$row['generation_id']]);
    }
    if($mysql){
        $q=$pdo->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='vp3_coding_canvas_image_requests_v1' AND INDEX_NAME='idx_canvas_images_owner_day_v1'");$q->execute();
        if(!$q->fetchColumn())$pdo->exec('CREATE INDEX idx_canvas_images_owner_day_v1 ON vp3_coding_canvas_image_requests_v1(owner_user_id,canvas_id,created_at)');
    }else $pdo->exec('CREATE INDEX IF NOT EXISTS idx_canvas_images_owner_day_v1 ON vp3_coding_canvas_image_requests_v1(owner_user_id,canvas_id,created_at)');
}

function vp3_coding_canvas_images_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT canvas_id,owner_user_id,agent_id,conversation_id,settings_version,grant_generation,reuse_version,enabled,
            phone_enabled,edit_enabled,daily_limit,automatic_triggers_json,timer_interval_seconds,revision,source_hash,updated_at FROM vp3_coding_canvas_image_permissions_v1 WHERE 1=0');
        $pdo->query('SELECT request_key,canvas_id,owner_user_id,agent_id,conversation_id,revision,source_hash,grant_generation,
            request_id,generation_id,plan_hash,trigger_kind,event_key_hash,actor_json,reference_json,output_asset_id,output_hash,created_at FROM vp3_coding_canvas_image_requests_v1 WHERE 1=0');
        $pdo->query('SELECT canvas_id,revision,generation_id,owner_user_id,agent_id,conversation_id,source_hash,output_asset_id,output_hash,grant_id,created_at FROM vp3_coding_canvas_image_reuse_v1 WHERE 1=0');
        $pdo->query('SELECT canvas_id,revision,owner_user_id,agent_id,conversation_id,source_hash,selection_version,selections_json FROM vp3_coding_canvas_image_selections_v1 WHERE 1=0');
        $pdo->query('SELECT operation_key,canvas_id,revision,plan_hash,committed_version,created_at FROM vp3_coding_canvas_image_selection_ops_v1 WHERE 1=0');
        return vp3_conversation_images_ready_v1($pdo)&&vp3_call_image_review_ready_v1($pdo);
    }catch(PDOException){return false;}
}
