<?php
declare(strict_types=1);

function vp3_discovery_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT owner_user_id,agent_id,conversation_id,policy_revision,revision,body_json FROM agent_discovery_v1 WHERE 1=0');
        $pdo->query('SELECT owner_user_id,agent_id,conversation_id,activity_id,parent_id,folder_id FROM agent_learning_folders_v1 WHERE 1=0');
        $pdo->query('SELECT knowledge_id,owner_user_id,agent_id,conversation_id,revision,lesson_json,progress_json,updated_epoch FROM agent_education_lessons_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}

function vp3_discovery_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install discovery settings outside a transaction.');
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_discovery_v1 (
        owner_user_id BIGINT NOT NULL, agent_id BIGINT NOT NULL, conversation_id BIGINT NOT NULL,
        policy_revision VARCHAR(32) NOT NULL, revision BIGINT NOT NULL, body_json TEXT NOT NULL,
        PRIMARY KEY(owner_user_id,agent_id,conversation_id)
    )'.$suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_personal_settings_v1 (
        owner_user_id BIGINT NOT NULL, agent_id BIGINT NOT NULL,
        specialist VARCHAR(48) NOT NULL, setting_name VARCHAR(48) NOT NULL,
        revision BIGINT NOT NULL, body_json TEXT NOT NULL,
        PRIMARY KEY(owner_user_id,agent_id,specialist,setting_name)
    )'.$suffix);
    // Both ends are ordinary owner folders. Losing either never removes the other.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_learning_folders_v1 (
        owner_user_id BIGINT NOT NULL, agent_id BIGINT NOT NULL, conversation_id BIGINT NOT NULL,
        activity_id CHAR(64) NOT NULL, parent_id BIGINT NOT NULL, folder_id BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,agent_id,conversation_id,activity_id), UNIQUE(owner_user_id,folder_id)
    )'.$suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_education_lessons_v1 (
        knowledge_id BIGINT NOT NULL PRIMARY KEY, owner_user_id BIGINT NOT NULL, agent_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL, revision BIGINT NOT NULL, lesson_json TEXT NOT NULL,
        progress_json TEXT NOT NULL, updated_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,agent_id,conversation_id,updated_epoch,knowledge_id)
    )'.$suffix);
}
