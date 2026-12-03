<?php
declare(strict_types=1);
function taskRoutinesFixtureV3(PDO $pdo): void
{
    if(!column_exists('users','display_name'))$pdo->exec("ALTER TABLE users ADD display_name TEXT DEFAULT 'Fixture Owner'");
    if(!table_exists('user_agents'))$pdo->exec("CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,display_name TEXT,is_active INTEGER);INSERT INTO user_agents VALUES(7,1,'Agent',1),(8,1,'Other Agent',1),(9,2,'Foreign Agent',1)");
    if(!table_exists('vp3_phone_devices_v1')){
        vp3_phone_schema_v1($pdo);
        foreach([['a',1,'Kitchen'],['b',1,'Shopping'],['c',2,'Foreign']] as [$letter,$owner,$name])$pdo->prepare("INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at) VALUES(?,?,?,?,?,'approved',1,'off',?,?,?)")->execute([str_repeat($letter,32),$owner,vp3_extension_hash_v2000(str_repeat($letter,43)),$name,'companion',time(),time()+86400,time()]);
    }
    vp3_task_routines_schema_v3($pdo);vp3_task_phone_shares_schema_v3($pdo);
}
