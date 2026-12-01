<?php
declare(strict_types=1);

// Exercise real subscription composition and durable SQLite management storage.
// No provider, carrier, payment, model or external write is performed.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', static fn(): string=>gmdate('Y-m-d H:i:s'));
$GLOBALS['specialist_participant'] = null;
function db(): PDO { return $GLOBALS['pdo']; }
function table_exists(string $table): bool {
    $q = db()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?"); $q->execute([$table]); return $q->fetchColumn() !== false;
}
function has_permission(string $key, ?array $user = null): bool {
    if (!$user || empty($user['is_active'])) return false;
    return match ($key) {
        'account.access'=>true, 'chat.access'=>!empty($user['chat_access']),
        'profile_agent.access'=>!empty($user['profile_access']), 'artist_listening.access'=>!empty($user['transcript_access']),
        'users.manage'=>($user['role'] ?? '') === 'admin', default=>false,
    };
}
function vp3_participant_scope_v1(): mixed { return $GLOBALS['specialist_participant']; }
require dirname(__DIR__,2).'/includes/subscription-schema.php';
require dirname(__DIR__,2).'/includes/subscription-entitlements-v340.php';
require dirname(__DIR__,2).'/includes/subscription-access.php';
require dirname(__DIR__,2).'/includes/agent-specialist-management-v1.php';
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER,chat_access INTEGER,profile_access INTEGER,transcript_access INTEGER)');
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER NULL,metadata_json TEXT NULL,PRIMARY KEY(package_id,capability_key))');
$pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,package_id INTEGER,status TEXT,starts_at DATETIME,ends_at DATETIME NULL)');
$pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER NULL,status TEXT,starts_at DATETIME,ends_at DATETIME NULL)');
foreach (['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table) $pdo->exec('CREATE TABLE '.$table.'(id INTEGER PRIMARY KEY)');
$pdo->exec("INSERT INTO users VALUES(1,'member',1,1,1,1),(2,'member',1,1,1,1),(3,'admin',1,1,1,1)");
$pdo->exec('CREATE TABLE agent_development_controls_v1(owner_user_id INTEGER PRIMARY KEY,mode TEXT,epoch INTEGER)');
$pdo->exec("INSERT INTO agent_development_controls_v1 VALUES(3,'off',2)");
$pdo->exec('CREATE TABLE agent_memory_items(user_id INTEGER,memory_type TEXT,subject TEXT,is_active INTEGER,metadata_json TEXT)');
$pdo->prepare("INSERT INTO agent_memory_items VALUES(2,'initiative_policy','owner-opt-in',1,?)")->execute(['{"enabled":false}']);
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'legacy-fixture','Existing package','Fixture',100,0,0,0,1,1),(2,'managed-fixture','One specialist','Fixture',100,0,0,0,1,1)");
foreach ([1,2] as $package) foreach (['main_ai.access','profile_agent.access','transcription.access'] as $key) {
    $pdo->prepare('INSERT INTO package_entitlements VALUES(?,?,1,NULL,NULL)')->execute([$package,$key]);
}
$pdo->exec("INSERT INTO package_entitlements VALUES(2,'specialists.extra_slots',1,1,NULL),(2,'specialist.gmail.access',1,NULL,NULL),(2,'specialist.coding.access',1,NULL,NULL),(2,'specialist.image-generator.access',1,NULL,NULL)");
$q = $pdo->prepare("INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(?,?,'active',?)");
$q->execute([1,1,gmdate('Y-m-d H:i:s',time()-100)]);
$pdo->exec("INSERT INTO settings VALUES('casual_checkin_owner_1','0')");
$checks = 0;
function sm_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAIL '.$message); $GLOBALS['checks']++; }
function sm_user(int $id): array { $q = db()->prepare('SELECT * FROM users WHERE id=?'); $q->execute([$id]); return $q->fetch(); }
function sm_reject(callable $operation, int $status, string $message): void {
    try { $operation(); } catch (Throwable $error) { sm_check($error->getCode() === $status, $message.' ('.get_class($error).': '.$error->getMessage().')'); return; }
    throw new RuntimeException('FAIL '.$message.' did not reject');
}
function sm_item(array $state, string $id): array { foreach ($state['specialists'] as $row) if ($row['id'] === $id) return $row; throw new RuntimeException('Missing specialist'); }
function sm_save(int $owner, string $id, array $changes): array {
    $state = vp3_specialist_management_state_v1(db(), sm_user($owner));
    return vp3_specialist_management_update_v1(db(), sm_user($owner), $id, $state['revision'], $changes);
}
function sm_active(array $state): array { return array_column(array_filter($state['specialists'], static fn(array $r): bool=>$r['active']), 'id'); }

