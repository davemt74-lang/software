<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';
function vp3_call_image_followups_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new LogicException('Install call image follow-up receipts outside a transaction.');
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_call_image_followups_v1(
        id CHAR(36) PRIMARY KEY,request_key CHAR(64) NOT NULL UNIQUE,call_id BIGINT NOT NULL,owner_user_id BIGINT NOT NULL,
        agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,generation_id CHAR(36) NOT NULL,source_hash CHAR(64) NOT NULL,
        kind VARCHAR(16) NOT NULL,request_text TEXT NOT NULL,state VARCHAR(16) NOT NULL DEFAULT 'pending',
        input_hash CHAR(64) NULL,result_json TEXT NULL,knowledge_id BIGINT NULL,project_id CHAR(36) NULL,
        created_epoch BIGINT NOT NULL,decided_epoch BIGINT NULL)".$suffix);
    foreach(['source_hash'=>"CHAR(64) NOT NULL DEFAULT ''",'state'=>"VARCHAR(16) NOT NULL DEFAULT 'pending'",'input_hash'=>'CHAR(64) NULL','result_json'=>'TEXT NULL','knowledge_id'=>'BIGINT NULL','project_id'=>'CHAR(36) NULL','decided_epoch'=>'BIGINT NULL'] as $column=>$definition)
        if(!schema_metadata_column_exists($pdo,'vp3_call_image_followups_v1',$column))$pdo->exec('ALTER TABLE vp3_call_image_followups_v1 ADD COLUMN '.$column.' '.$definition);
}
function vp3_call_image_followups_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT id,request_key,call_id,owner_user_id,agent_id,conversation_id,generation_id,source_hash,kind,request_text,state,input_hash,result_json,knowledge_id,project_id,created_epoch,decided_epoch FROM vp3_call_image_followups_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

