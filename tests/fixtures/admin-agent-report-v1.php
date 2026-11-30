<?php
declare(strict_types=1);
require_once __DIR__.'/admin-dashboard-v1.php';
require_once dirname(__DIR__,2).'/includes/admin-agent-report-v1.php';

function admin_report_fixture_seed(PDO $pdo):void
{
    dashboard_fixture_seed($pdo);$sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';$id=$sqlite?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("CREATE TABLE user_agents(id $id,owner_user_id INTEGER,agent_key VARCHAR(80),display_name VARCHAR(190),agent_role VARCHAR(40),engine_key VARCHAR(40),instructions TEXT,is_default INTEGER,is_profile_agent INTEGER,is_active INTEGER,voice_enabled INTEGER,retired_at DATETIME NULL)");
    foreach(['user_agent_preferences','user_data_policies','user_agent_data_rules','user_relationships','user_data_policy_audit'] as $table)$pdo->exec('CREATE TABLE '.$table.'(id INTEGER)');
    $pdo->exec("CREATE TABLE chat_conversations(id $id,user_id INTEGER,user_agent_id INTEGER,artist_workspace_id INTEGER NULL,title VARCHAR(190),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE chat_messages(id $id,conversation_id INTEGER,user_id INTEGER NULL,role VARCHAR(20),message TEXT,context_json TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $q=$pdo->prepare('INSERT INTO user_agents(id,owner_user_id,agent_key,display_name,agent_role,is_default,is_profile_agent,is_active) VALUES (?,?,?,?,?,0,0,1)');
    foreach([[11,1,VP3_ADMIN_AGENT_KEY_V1,'VP3 Admin','platform_admin'],[12,1,'personal','Personal Agent','personal'],[13,4,VP3_ADMIN_AGENT_KEY_V1,'Other Admin','platform_admin']] as $row)$q->execute($row);
    $pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES (71,1,11,'Admin operations'),(72,1,12,'PRIVATE-PERSONAL'),(73,4,13,'PRIVATE-OTHER-ADMIN')");
}

function admin_report_fixture_principal():array
{return ['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>11,'display_name'=>'VP3 Admin'];}
