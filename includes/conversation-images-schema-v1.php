<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/call-image-followups-schema-v1.php';
require_once __DIR__.'/call-visuals-schema-v1.php';

/** Installer only. These are grants and receipts; the native image queue owns execution. */
function vp3_conversation_images_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new LogicException('Install image metadata outside a transaction.');
    vp3_call_image_followups_install_v1($pdo);
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_canvas_image_chat_v1(
        generation_id CHAR(36) PRIMARY KEY,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,
        canvas_id CHAR(36) NOT NULL,revision INTEGER NOT NULL,area_name VARCHAR(40) NOT NULL,
        selection_token CHAR(64) NOT NULL,permission_token CHAR(64) NOT NULL,source_id CHAR(36) NOT NULL,
        request_id CHAR(36) NOT NULL,created_epoch BIGINT NOT NULL,
        FOREIGN KEY(canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE)".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_call_image_grants_v1(
        call_id BIGINT PRIMARY KEY,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,
        grant_id CHAR(64) NOT NULL,enabled INTEGER NOT NULL DEFAULT 0,revision INTEGER NOT NULL DEFAULT 1,
        owner_fingerprint CHAR(64) NOT NULL,session_hash CHAR(64) NOT NULL,participation_hash CHAR(64) NOT NULL,
        control_revision INTEGER NOT NULL,device_id CHAR(32) NULL,enrollment_json TEXT NULL,created_epoch BIGINT NOT NULL)".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_call_image_requests_v1(
        request_key CHAR(64) PRIMARY KEY,call_id BIGINT NOT NULL,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL,grant_id CHAR(64) NOT NULL,source_seq INTEGER NOT NULL,generation_id CHAR(36) NOT NULL UNIQUE,
        prompt_hash CHAR(64) NOT NULL,posted_message_id BIGINT NULL,delivery_state VARCHAR(16) NOT NULL DEFAULT 'pending',
        item_ref CHAR(32) NULL,notice TEXT NULL,notice_seq INTEGER NOT NULL,notice_claimed INTEGER NOT NULL DEFAULT 0,
        created_epoch BIGINT NOT NULL,UNIQUE(call_id,grant_id,source_seq))".$suffix);
    foreach([
        'vp3_canvas_image_chat_v1'=>['selection_token'=>"CHAR(64) NOT NULL DEFAULT ''",'permission_token'=>"CHAR(64) NOT NULL DEFAULT ''"],
        'vp3_call_image_grants_v1'=>['enabled'=>'INTEGER NOT NULL DEFAULT 0','enrollment_json'=>'TEXT NULL'],
        'vp3_call_image_requests_v1'=>['delivery_state'=>"VARCHAR(16) NOT NULL DEFAULT 'blocked'",'notice_claimed'=>'INTEGER NOT NULL DEFAULT 1',
            'reference_json'=>'TEXT NULL','parent_generation_id'=>'CHAR(36) NULL','review_revision'=>'INTEGER NOT NULL DEFAULT 0',
            'input_hash'=>"CHAR(64) NOT NULL DEFAULT ''",'opened_epoch'=>'BIGINT NULL'],
    ] as $table=>$columns)foreach($columns as $column=>$definition){
        if(!schema_metadata_column_exists($pdo,$table,$column))$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$definition);
    }
    if(!schema_metadata_column_exists($pdo,'vp3_call_image_grants_v1','reference_enabled'))
        $pdo->exec('ALTER TABLE vp3_call_image_grants_v1 ADD COLUMN reference_enabled INTEGER NOT NULL DEFAULT 0');
    vp3_call_visuals_install_v1($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_call_image_reviews_v1(
        call_id BIGINT PRIMARY KEY,grant_id CHAR(64) NOT NULL,revision INTEGER NOT NULL DEFAULT 0,
        selected_generation_id CHAR(36) NULL,reference_json TEXT NULL,updated_epoch BIGINT NOT NULL)".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_call_image_review_actions_v1(
        action_key CHAR(64) PRIMARY KEY,call_id BIGINT NOT NULL,grant_id CHAR(64) NOT NULL,
        input_hash CHAR(64) NOT NULL,generation_id CHAR(36) NULL,kind VARCHAR(16) NOT NULL DEFAULT 'mutation',created_epoch BIGINT NOT NULL)".$suffix);
    foreach([
        'vp3_call_image_reviews_v1'=>['grant_id'=>"CHAR(64) NOT NULL DEFAULT ''",'revision'=>'INTEGER NOT NULL DEFAULT 0',
            'selected_generation_id'=>'CHAR(36) NULL','reference_json'=>'TEXT NULL','updated_epoch'=>'BIGINT NOT NULL DEFAULT 0'],
        'vp3_call_image_review_actions_v1'=>['call_id'=>'BIGINT NOT NULL DEFAULT 0','grant_id'=>"CHAR(64) NOT NULL DEFAULT ''",
            'input_hash'=>"CHAR(64) NOT NULL DEFAULT ''",'generation_id'=>'CHAR(36) NULL','kind'=>"VARCHAR(16) NOT NULL DEFAULT 'mutation'",'created_epoch'=>'BIGINT NOT NULL DEFAULT 0'],
    ] as $table=>$columns)foreach($columns as $column=>$definition){
        if(!schema_metadata_column_exists($pdo,$table,$column))$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$definition);
    }

}
function vp3_conversation_images_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT generation_id,selection_token,permission_token FROM vp3_canvas_image_chat_v1 WHERE 1=0');
        $pdo->query('SELECT call_id,enabled,enrollment_json FROM vp3_call_image_grants_v1 WHERE 1=0');
        $pdo->query('SELECT request_key,delivery_state,notice_claimed FROM vp3_call_image_requests_v1 WHERE 1=0');return true;
    }catch(PDOException){return false;}
}

function vp3_call_image_review_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT call_id,reference_enabled FROM vp3_call_image_grants_v1 WHERE 1=0');
        $pdo->query('SELECT reference_json,parent_generation_id,review_revision,input_hash,opened_epoch FROM vp3_call_image_requests_v1 WHERE 1=0');
        $pdo->query('SELECT call_id,grant_id,revision,selected_generation_id,reference_json,updated_epoch FROM vp3_call_image_reviews_v1 WHERE 1=0');
        $pdo->query('SELECT action_key,input_hash,generation_id,kind FROM vp3_call_image_review_actions_v1 WHERE 1=0');return vp3_call_image_followups_ready_v1($pdo)&&vp3_call_visuals_ready_v1($pdo);
    }catch(PDOException){return false;}
}
