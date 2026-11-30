<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';
function vp3_call_visuals_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new LogicException('Install call visual metadata outside a transaction.');
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    foreach(['visual_suggestions','apps_enabled','app_phone_enabled'] as $column)
        if(!schema_metadata_column_exists($pdo,'vp3_call_image_grants_v1',$column))$pdo->exec('ALTER TABLE vp3_call_image_grants_v1 ADD COLUMN '.$column.' INTEGER NOT NULL DEFAULT 0');
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_call_visual_proposals_v1(
        call_id BIGINT PRIMARY KEY,proposal_id CHAR(36) NOT NULL UNIQUE,owner_user_id BIGINT NOT NULL,grant_id CHAR(64) NOT NULL,
        source_seq INTEGER NOT NULL,prompt TEXT NOT NULL,title VARCHAR(80) NOT NULL,state VARCHAR(16) NOT NULL DEFAULT 'pending',
        expires_epoch BIGINT NOT NULL,generation_id CHAR(36) NULL,created_epoch BIGINT NOT NULL)".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_call_app_requests_v1(
        request_id CHAR(36) PRIMARY KEY,call_id BIGINT NOT NULL UNIQUE,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL,grant_id CHAR(64) NOT NULL,source_seq INTEGER NOT NULL,prompt_hash CHAR(64) NOT NULL,
        run_id BIGINT NOT NULL UNIQUE,canvas_id CHAR(36) NOT NULL UNIQUE,delivery_state VARCHAR(16) NOT NULL DEFAULT 'pending',
        delivered_revision INTEGER NULL,item_ref CHAR(32) NULL,notice TEXT NULL,notice_claimed INTEGER NOT NULL DEFAULT 0,
        created_epoch BIGINT NOT NULL)".$tail);
    foreach(['vp3_call_visual_proposals_v1'=>['state'=>"VARCHAR(16) NOT NULL DEFAULT 'declined'",'generation_id'=>'CHAR(36) NULL'],
        'vp3_call_app_requests_v1'=>['delivery_state'=>"VARCHAR(16) NOT NULL DEFAULT 'blocked'",'delivered_revision'=>'INTEGER NULL','item_ref'=>'CHAR(32) NULL','notice'=>'TEXT NULL','notice_claimed'=>'INTEGER NOT NULL DEFAULT 1']] as $table=>$columns)
        foreach($columns as $column=>$definition)if(!schema_metadata_column_exists($pdo,$table,$column))$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$definition);
}
function vp3_call_visuals_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT visual_suggestions,apps_enabled,app_phone_enabled FROM vp3_call_image_grants_v1 WHERE 1=0');
        $pdo->query('SELECT call_id,proposal_id,owner_user_id,grant_id,source_seq,prompt,title,state,expires_epoch,generation_id,created_epoch FROM vp3_call_visual_proposals_v1 WHERE 1=0');
        $pdo->query('SELECT request_id,call_id,owner_user_id,agent_id,conversation_id,grant_id,source_seq,prompt_hash,run_id,canvas_id,delivery_state,delivered_revision,item_ref,notice,notice_claimed,created_epoch FROM vp3_call_app_requests_v1 WHERE 1=0');return true;
    }catch(PDOException){return false;}
}
