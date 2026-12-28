<?php
declare(strict_types=1);

// Fixtures only. Opt into MariaDB with VP3_R7_TEST_MYSQL=1 on a disposable
// test server. Only the uniquely named database created here is altered.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../includes/homeserver-release-inventory-r7.php';
require_once __DIR__.'/../includes/main-feed-push-schema-v1.php';
require_once __DIR__.'/../includes/phone-agent-workspace-schema-v1.php';

function inventory_assert_r7(bool $pass,string $name):void
{
    if (!$pass) throw new RuntimeException($name);
}
function inventory_fixture_r7(PDO $pdo,bool $mysql):void
{
    $tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY)$tail");
    $pdo->exec("CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY)$tail");
    $pdo->exec("CREATE TABLE vp3_phone_devices_v1(owner_user_id INT UNSIGNED,id CHAR(32),PRIMARY KEY(owner_user_id,id))$tail");
    $pdo->exec("CREATE TABLE vp3_phone_agent_ingestion_v1(owner_user_id INT UNSIGNED,device_id CHAR(32),checked_epoch BIGINT,PRIMARY KEY(owner_user_id,device_id))$tail");
    $pdo->exec("INSERT INTO vp3_phone_agent_ingestion_v1 VALUES(1,'private-fixture',42)");
    $read=static function()use($pdo,$mysql):array {
        $pdo->exec($mysql?'START TRANSACTION READ ONLY':'PRAGMA query_only=ON');
        try { return homeserver_release_inventory_r7($pdo); }
        finally { $pdo->exec($mysql?'ROLLBACK':'PRAGMA query_only=OFF'); }
    };
    $legacy=$read();
    inventory_assert_r7(!array_filter($legacy['release_schema_checks']),'Legacy copy should not qualify');
    for ($i=1;$i<=2;$i++) {
        music_provider_publish_install($pdo);
        music_connect_install($pdo);
        vp3_phone_agent_workspace_worker_install_v1($pdo);
        vp3_main_push_install_v1($pdo);
        vp3_role_install_v3($pdo);
        vp3_annotated_onboarding_install_v1($pdo);
        vp3_annotated_limits_install_v1($pdo);
        $report=$read();
        inventory_assert_r7($report['release_schema_ready'],'Upgrade '.$i.' failed '.json_encode($report['release_schema_checks']));
        inventory_assert_r7(!str_contains(json_encode($report),'private-fixture'),'Private data leaked');
        inventory_assert_r7((int)$pdo->query("SELECT checked_epoch FROM vp3_phone_agent_ingestion_v1 WHERE device_id='private-fixture'")->fetchColumn()===42,'Legacy row lost');
    }
    $pdo->exec('DROP INDEX attention_due_v8'.($mysql?' ON vp3_report_attention_v8':''));
    $pdo->exec('DROP INDEX idx_annotated_limits_expiry_v1'.($mysql?' ON annotated_limits_v1':''));
    $pdo->exec('ALTER TABLE vp3_phone_agent_ingestion_v1 DROP COLUMN scan_positions');
    $pdo->exec('ALTER TABLE music_provider_artist_v1 DROP COLUMN snapshot');
    $pdo->exec('DROP TABLE annotated_onboarding_v1');
    $pdo->exec('CREATE TABLE annotated_onboarding_v1(user_id INT,milestone VARCHAR(48),achieved_at DATETIME)');
    $incomplete=$read();
    $failed=array_keys(array_filter($incomplete['release_schema_checks'],fn($ready)=>!$ready));
    inventory_assert_r7($failed===['1355.connect_tools_ready','1355.phone','1355.attention','1357.onboarding','1357.limits'],
        'Incorrect feature isolation '.json_encode($failed));
    echo 'PASS '.$report['engine'].' '.$report['server_version']." legacy, two upgrades, nine read-only checks, preserved row, five isolated faults\n";
}

$unknown=homeserver_release_inventory_r7(null,'not-a-commit');
inventory_assert_r7(!$unknown['release_schema_ready']&&$unknown['source_commit_declared']===null,'Missing proof');
inventory_assert_r7($unknown['phone']['shopping_cache_prefix']==='vp3-shopping-v2:'&&count($unknown['sdk_profiles'])>=2,'Source inventory');
inventory_assert_r7(in_array('deployed_cloud',$unknown['unverified'],true)&&in_array('installed_sdk',$unknown['unverified'],true),'Claims');
inventory_fixture_r7(new PDO('sqlite::memory:'),false);
if (getenv('VP3_R7_TEST_MYSQL')==='1') {
    $pdo=new PDO((string)getenv('VP3_CONNECTION_MYSQL_DSN'),(string)getenv('VP3_CONNECTION_MYSQL_USER'),
        (string)getenv('VP3_CONNECTION_MYSQL_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db='hs_inventory_'.bin2hex(random_bytes(10));
    $pdo->exec("CREATE DATABASE $db");
    try {
        $pdo->exec("USE $db");
        inventory_fixture_r7($pdo,true);
    } finally { $pdo->exec("DROP DATABASE $db"); }
}
