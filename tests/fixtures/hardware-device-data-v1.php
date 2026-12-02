<?php
declare(strict_types=1);

/** Disposable storage only; production services and HTTP boundary are used unchanged. */
function fixture_device_storage_v1(PDO $pdo): void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $opt=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $auto=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec('CREATE TABLE IF NOT EXISTS users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL,role VARCHAR(20))'.$opt);
    foreach([1,2] as $id){$q=$pdo->prepare('INSERT INTO users(id,is_active,role) VALUES(?,1,?)');$q->execute([$id,'owner']);}
    vp3_hardware_builds_install_v1($pdo);
    $pdo->exec('CREATE TABLE vp3_hardware_owned_units_v1(id CHAR(36) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,name VARCHAR(80),snapshot_json TEXT NOT NULL,UNIQUE(id,owner_user_id))'.$opt);
    foreach([['10000000-0000-4000-8000-000000000001',1,'audio-starter-v1'],['10000000-0000-4000-8000-000000000002',1,'audio-starter-v1'],['10000000-0000-4000-8000-000000000003',2,'audio-starter-v1']] as [$id,$owner,$profile]){
        $pdo->prepare('INSERT INTO vp3_hardware_owned_units_v1(id,owner_user_id,name,snapshot_json) VALUES(?,?,?,?)')->execute([$id,$owner,'Purchased test kit',json_encode(['kit_id'=>$profile])]);
    }
    $pdo->exec('CREATE TABLE user_agents(id BIGINT PRIMARY KEY,owner_user_id INT UNSIGNED,is_active SMALLINT,is_profile_agent SMALLINT,agent_role VARCHAR(30),retired_at BIGINT NULL)'.$opt);
    $pdo->exec('CREATE TABLE chat_conversations(id BIGINT PRIMARY KEY,user_id INT UNSIGNED,user_agent_id BIGINT NULL,team_workspace_id BIGINT NULL,is_shared SMALLINT NOT NULL DEFAULT 0)'.$opt);
    $pdo->exec('INSERT INTO chat_conversations(id,user_id) VALUES(101,1),(202,2)');
    $pdo->exec("CREATE TABLE chat_messages(id $auto,conversation_id BIGINT NOT NULL,user_id INT UNSIGNED NULL,role VARCHAR(20),message TEXT,context_json TEXT)".$opt);
}
