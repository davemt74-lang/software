<?php
declare(strict_types=1);

/** Permission and provenance records only; Image Specialist remains the execution queue. */
function vp3_coding_canvas_images_schema_v1(PDO $pdo): void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $options=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvas_image_permissions_v1 (
        canvas_id CHAR(36) PRIMARY KEY,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,
        settings_version BIGINT NOT NULL DEFAULT 1,grant_generation BIGINT NOT NULL DEFAULT 1,
        enabled INTEGER NOT NULL DEFAULT 0,phone_enabled INTEGER NOT NULL DEFAULT 0,daily_limit INTEGER NOT NULL DEFAULT 5,
        revision INTEGER NOT NULL,source_hash CHAR(64) NOT NULL,updated_at VARCHAR(32) NOT NULL,
        FOREIGN KEY(canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE)".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvas_image_requests_v1 (
        request_key CHAR(64) PRIMARY KEY,canvas_id CHAR(36) NOT NULL,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL,revision INTEGER NOT NULL,source_hash CHAR(64) NOT NULL,grant_generation BIGINT NOT NULL,
        request_id CHAR(36) NOT NULL,generation_id CHAR(36) NOT NULL UNIQUE,plan_hash CHAR(64) NOT NULL,
        actor_json TEXT NULL,output_asset_id BIGINT NULL,output_hash CHAR(64) NULL,created_at VARCHAR(32) NOT NULL,
        FOREIGN KEY(canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE)".$options);
    if($mysql){
        $q=$pdo->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='vp3_coding_canvas_image_requests_v1' AND INDEX_NAME='idx_canvas_images_owner_day_v1'");$q->execute();
        if(!$q->fetchColumn())$pdo->exec('CREATE INDEX idx_canvas_images_owner_day_v1 ON vp3_coding_canvas_image_requests_v1(owner_user_id,canvas_id,created_at)');
    }else $pdo->exec('CREATE INDEX IF NOT EXISTS idx_canvas_images_owner_day_v1 ON vp3_coding_canvas_image_requests_v1(owner_user_id,canvas_id,created_at)');
}

function vp3_coding_canvas_images_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT canvas_id,owner_user_id,agent_id,conversation_id,settings_version,grant_generation,enabled,
            phone_enabled,daily_limit,revision,source_hash,updated_at FROM vp3_coding_canvas_image_permissions_v1 WHERE 1=0');
        $pdo->query('SELECT request_key,canvas_id,owner_user_id,agent_id,conversation_id,revision,source_hash,grant_generation,
            request_id,generation_id,plan_hash,actor_json,output_asset_id,output_hash,created_at FROM vp3_coding_canvas_image_requests_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}
