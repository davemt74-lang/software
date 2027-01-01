<?php
declare(strict_types=1);

// Test bootstrap for the unmodified API scripts in a disposable document root.
// Only the CLI driver can create fixtures, inject receipt failures or inspect results.
if (!in_array(PHP_SAPI,['cli','cli-server'],true)
    || (PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1')) exit;
ini_set('zend.exception_ignore_args','1');
$dsn = (string)getenv('VP3_CONNECTION_MYSQL_DSN');
$schema = (string)getenv('VP3_JOINT_SCHEMA');
if (!preg_match('/^mysql:host=127\.0\.0\.1(?:;port=\d+)?(?:;dbname=\w+|;charset=utf8mb4)*$/D',$dsn)
    || !preg_match('/^hs_joint_test_[a-f0-9]{16}$/D',$schema)) {
    throw new RuntimeException('Use the Python driver and a disposable loopback MySQL fixture.');
}
$pdo = new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER') ?: 'root',getenv('VP3_CONNECTION_MYSQL_PASSWORD') ?: '',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
function db(): PDO { return $GLOBALS['pdo']; }
function table_exists(string $name): bool {
    $query = db()->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $query->execute([$name]);
    return (bool)$query->fetchColumn();
}
function column_exists(string $name,string $column): bool {
    $query = db()->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $query->execute([$name,$column]);
    return (bool)$query->fetchColumn();
}

$command = PHP_SAPI === 'cli' ? ($argv[1] ?? '') : 'http';
if ($command === 'create') {
    $pdo->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    exit;
}
if ($command === 'drop') {
    $pdo->exec("DROP DATABASE $schema");
    exit;
}
$pdo->exec("USE $schema");
require_once __DIR__.'/../includes/agent-scheduling-v430.php';
require_once __DIR__.'/../includes/agent-commerce-v800.php';
if ($command === 'http') return;

if ($command === 'effects') {
    echo json_encode([
        'bookings'=>$pdo->query('SELECT id FROM agent_scheduling_bookings ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
        'fulfillments'=>$pdo->query("SELECT order_id FROM agent_commerce_audit_v800
            WHERE event_type LIKE 'profile_fulfillment_%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
    ],JSON_THROW_ON_ERROR);
    exit;
}
if ($command === 'interrupt' || $command === 'restore') {
    // Fail only the final receipt save, after the independent domain commit.
    foreach (['scheduling','commerce_agent'] as $kind) {
        $pdo->exec($command === 'restore' ? "DROP TRIGGER block_$kind" :
            "CREATE TRIGGER block_$kind BEFORE UPDATE ON homeserver_{$kind}_idempotency
             FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated receipt failure'");
    }
    exit;
}
if ($command !== 'seed') throw new InvalidArgumentException('Unknown fixture command.');

require_once __DIR__.'/../includes/homeserver-scheduling-connector-v620.php';
require_once __DIR__.'/../includes/homeserver-commerce-agent-v1000.php';
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active TINYINT DEFAULT 1) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE user_agents(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('INSERT INTO users(id) VALUES(1)');
$pdo->exec('CREATE TABLE homeserver_connections(user_id INT UNSIGNED PRIMARY KEY, device_id VARCHAR(100),
    status VARCHAR(20),relay_token_enc TEXT,homeserver_token_enc TEXT) ENGINE=InnoDB');
$pdo->exec("INSERT INTO homeserver_connections VALUES(1,'fixture','paired','relay','home')");
homeserver_scheduling_v620_ensure_schema($pdo);
homeserver_commerce_agent_v1000_ensure_schema($pdo);
agent_scheduling_ensure_schema_v430($pdo);
agent_commerce_ensure_schema_v800($pdo);
$pdo->exec("INSERT INTO agent_scheduling_schedules(id,owner_user_id,slug) VALUES(1,1,'test')");
$pdo->exec("INSERT INTO agent_scheduling_event_types(id,schedule_id,slug,title) VALUES(1,1,'test','Fixture')");
$pdo->exec('INSERT INTO agent_scheduling_availability(schedule_id,weekday,start_minute,end_minute)
    VALUES(1,0,0,1440),(1,1,0,1440),(1,2,0,1440),(1,3,0,1440),(1,4,0,1440),(1,5,0,1440),(1,6,0,1440)');
foreach ([1,2] as $id) {
    $pdo->prepare("INSERT INTO agent_commerce_orders_v800
        (id,order_number,owner_user_id,payment_status,order_status,total_cents,amount_paid_cents,fulfillment_type,metadata_json)
        VALUES(?,?,1,'paid','paid',100,100,'manual',?)")->execute([$id,"fixture-$id",'{"source":"profile_commerce_v900"}']);
    $pdo->prepare("INSERT INTO agent_commerce_order_items_v800
        (order_id,title_snapshot,product_type_snapshot,fulfillment_type,unit_price_cents,total_cents)
        VALUES(?,'Fixture','service','manual',100,100)")->execute([$id]);
}

// Seed existing grants only. This test never provisions a live device or calls a relay.
$config = [
    'scheduling'=>['version'=>'v6.20','capabilities'=>['booking.create']],
    'commerce'=>['contract'=>VP3_COMMERCE_AGENT_CONTRACT,'contract_sha256'=>VP3_COMMERCE_AGENT_SHA256,
        'capabilities'=>array_keys(homeserver_commerce_agent_v1000_permissions())],
];
foreach (array_keys($config) as $kind) {
    $token = $config[$kind]['token'] = bin2hex(random_bytes(32));
    $hash = hash('sha256',$token);
    $table = homeserver_grant_r7_table($kind);
    $pdo->prepare("INSERT INTO $table(user_id,token_hash,token_enc,token_prefix,status,provisioned_at)
        VALUES(1,?,'fixture',?,'active',NOW())")->execute([$hash,substr($token,0,8)]);
    $route = homeserver_grant_r7_route(homeserver_grant_r7_row($pdo,1,$kind));
    $pdo->prepare("INSERT INTO homeserver_connector_grants(user_id,connector,revision,binding,state)
        VALUES(1,?,1,?,'active')")->execute([$kind,hash('sha256',$route.$hash)]);
    if (homeserver_grant_r7_authenticate($kind,$token)!==1) throw new RuntimeException('Grant fixture failed.');
}
echo json_encode($config,JSON_THROW_ON_ERROR);
