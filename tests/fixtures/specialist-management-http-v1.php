<?php
declare(strict_types=1);

// Authentication/session transport is a fixture. Subscription composition,
// management, quota reads, Soul storage and the HTTP controller are production.
define('STONEFELLOW_ROOT', getenv('VP3_SM1_TEST_ROOT'));
$pdo = $GLOBALS['pdo'] = new PDO(getenv('VP3_SM1_TEST_DSN'), null, null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', static fn(): string=>gmdate('Y-m-d H:i:s'));
function db(): PDO { return $GLOBALS['pdo']; }
function table_exists(string $table): bool {
    $q=db()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
    $q->execute([$table]);return $q->fetchColumn()!==false;
}
function has_permission(string $key, ?array $user=null): bool {
    if (!$user || empty($user['is_active'])) return false;
    return match($key) {
        'account.access'=>true,'chat.access'=>!empty($user['chat_access']),
        'profile_agent.access','artist_listening.access'=>true,
        'users.manage'=>($user['role']??'')==='admin',default=>false,
    };
}
function current_user(): ?array {
    if (isset($_SERVER['HTTP_X_FIXTURE_ANONYMOUS'])) return null;
    $q=db()->prepare('SELECT * FROM users WHERE id=?');
    $q->execute([(int)($_SERVER['HTTP_X_FIXTURE_USER']??1)]);return $q->fetch()?:null;
}
function csrf_token(): string { return 'fixture-sm1-csrf'; }
function vp3_participant_scope_v1(): mixed { return isset($_SERVER['HTTP_X_FIXTURE_PARTICIPANT'])?['participant'=>9]:null; }
require_once dirname(__DIR__,2).'/includes/subscriptions.php';
require_once dirname(__DIR__,2).'/includes/agent-specialist-management-v1.php';

if (!table_exists('users')) {
    $pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
    $pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER,chat_access INTEGER,display_name TEXT,email TEXT)');
    $pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
    $pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER NULL,metadata_json TEXT NULL,PRIMARY KEY(package_id,capability_key))');
    $pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status TEXT,starts_at DATETIME,ends_at DATETIME NULL,current_period_start DATETIME,current_period_end DATETIME,ai_token_override INTEGER NULL,assignment_source TEXT)');
    $pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER NULL,status TEXT,starts_at DATETIME,ends_at DATETIME NULL)');
    $pdo->exec('CREATE TABLE ai_token_credits(id INTEGER PRIMARY KEY,user_id INTEGER,remaining_amount INTEGER,expires_at DATETIME NULL)');
    $pdo->exec('CREATE TABLE ai_usage_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,subscription_id INTEGER,package_tokens_used INTEGER,created_at DATETIME)');
    $pdo->exec('CREATE TABLE ai_token_reservations(id INTEGER PRIMARY KEY,user_id INTEGER,reserved_tokens INTEGER,expires_at DATETIME)');
    $pdo->exec('CREATE TABLE subscription_audit_log(id INTEGER PRIMARY KEY)');
    vp3_specialist_management_ensure_schema_v1($pdo);
    $pdo->exec("INSERT INTO users VALUES(1,'member',1,1,'Owner One','one@example.test'),(2,'member',1,1,'Owner Two','two@example.test'),(3,'admin',1,1,'Admin','admin@example.test'),(4,'member',0,1,'Suspended','suspended@example.test'),(5,'member',1,0,'No Chat','nochat@example.test')");
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'fixture','Five extra specialists','Fixture',1000,0,0,0,1,1)");
    $pdo->exec("INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),(1,'profile_agent.access',1,NULL,NULL),(1,'transcription.access',1,NULL,NULL),(1,'specialists.extra_slots',1,5,NULL)");
    foreach(vp3_specialist_management_capability_catalog_v1() as $key=>$definition) {
        if ($key!=='specialists.extra_slots') $pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,NULL,NULL)')->execute([$key]);
    }
    $start=gmdate('Y-m-d H:i:s',time()-3600);$end=gmdate('Y-m-d H:i:s',time()+86400*28);
    $q=$pdo->prepare("INSERT INTO user_subscriptions VALUES(?,?,1,'active',?,NULL,?,?,NULL,'manual')");
    foreach([1,2,4,5] as $id)$q->execute([$id,$id,$start,$start,$end]);
    $pdo->prepare('INSERT INTO ai_usage_ledger VALUES(1,1,1,250,?)')->execute([gmdate('Y-m-d H:i:s')]);
    $pdo->prepare('INSERT INTO ai_token_reservations VALUES(1,1,50,?)')->execute([gmdate('Y-m-d H:i:s',time()+3600)]);
}
