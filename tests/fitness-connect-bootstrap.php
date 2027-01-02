<?php
declare(strict_types=1);

// This fixture replaces the Cloud site bootstrap in a temporary loopback web root.
// All account, client, code, token, specialist, entitlement and report logic is real.
if (PHP_SAPI !== 'cli-server' || !getenv('VP3_TEST_CLOUD_FILE') || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') {
    http_response_code(404);
    exit;
}
putenv('FITNESS_DATA_DIR='.getenv('VP3_TEST_CLIENT_DIR'));
require_once __DIR__.'/subscription-schema.php';
require_once __DIR__.'/subscription-entitlements-v340.php';
require_once __DIR__.'/subscription-access.php';
require_once __DIR__.'/connected-sites-v100.php';
require_once __DIR__.'/fitness-connection-v2.php';

// Translate just the connected-site MySQL dialect for a single-process SQLite fixture.
final class FitTestDatabase extends PDO
{
    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'CREATE TABLE IF NOT EXISTS user_connected_site')) {
            $statement = str_replace([
                'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY', "ENUM('active','revoked')",
                ' ON UPDATE CURRENT_TIMESTAMP', 'UNIQUE KEY uq_connected_site_user_app',
                ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ], ['INTEGER PRIMARY KEY', 'TEXT', '', 'UNIQUE', ''], $statement);
            $statement = preg_replace('/^\h*INDEX [^\n]+\n/m', '', $statement);
        }
        return parent::exec($statement);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace(' FOR UPDATE', '', $query);
        $query = preg_replace("/DATE_ADD\\(NOW\\(\\),INTERVAL (\\d+) (MINUTE|HOUR|DAY)\\)/i", "datetime('now','+$1 $2')", $query);
        return parent::prepare($query, $options);
    }
}
function db(): PDO
{
    static $db;
    if (!$db) {
        $db = new FitTestDatabase('sqlite:'.getenv('VP3_TEST_CLOUD_FILE'), null, null, [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
        $db->sqliteCreateFunction('NOW', static fn(): string=>gmdate('Y-m-d H:i:s'));
    }
    return $db;
}
function table_exists(string $name): bool { return schema_metadata_table_exists(db(), $name); }
function site_config(string $name, mixed $fallback=null): mixed { return $fallback; }
function vp3_participant_scope_v1(): mixed { return null; }
function has_permission(string $key, ?array $user=null): bool { return in_array($key, ['account.access','chat.access'], true); }
function require_permission(string $key): void { if (!has_permission($key)) throw new RuntimeException('permission'); }
function current_user(): array { return db()->query('SELECT * FROM users ORDER BY id DESC LIMIT 1')->fetch(); }
function system_agent_name(): string { return "Test Agent"; }
function e(mixed $text): string { return htmlspecialchars((string)$text, ENT_QUOTES); }
function csrf_field(): string { return '<input type="hidden" name="csrf_token" value="fixture">'; }
function verify_csrf(): bool { return ($_POST['csrf_token']??null) === 'fixture'; }
function url(string $path): string { return $path; }
function redirect(string $location): never { header('Location: '.$location, true, 303); exit; }
function flash(string $key, ?string $message=null): ?string
{
    $name = 'fixture-'.$key;
    if ($message !== null) {
        db()->prepare('REPLACE INTO settings VALUES(?,?)')->execute([$name, $message]);
        return null;
    }
    $q = db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $q->execute([$name]);
    $text = $q->fetchColumn();
    if ($text === false) return null;
    db()->prepare('DELETE FROM settings WHERE setting_key=?')->execute([$name]);
    return $text;
}

if (!table_exists('users')) {
    db()->exec("CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT);
        CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,is_shared INTEGER,updated_at TEXT);
        CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,user_id INTEGER,role TEXT,message TEXT,context_json TEXT,created_at TEXT);
        INSERT INTO chat_conversations VALUES(70,7,NULL,0,NULL),(71,7,NULL,1,NULL),(72,8,NULL,0,NULL);
        CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER,email TEXT,display_name TEXT);
        CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER);
        CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key));
        CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status TEXT,starts_at DATETIME,ends_at DATETIME);
        CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,status TEXT,starts_at DATETIME,ends_at DATETIME);");
    foreach (['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table) {
        db()->exec("CREATE TABLE $table(id INTEGER PRIMARY KEY)");
    }
    vp3_specialist_management_ensure_schema_v1(db());
    vp3_connected_sites_ensure_schema_v100(db());
    vp3_fit_install_v1(db());
    db()->exec("INSERT INTO users VALUES(7,'member',1,'member@example.test','Cloud Member');
        INSERT INTO subscription_packages VALUES(1,'fitness','Fitness','Fixture',100,0,0,0,1,1);
        INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),
            (1,'specialists.extra_slots',1,1,NULL),(1,'specialist.fitness.access',1,NULL,NULL);
        INSERT INTO user_subscriptions VALUES(1,7,1,'active','2025-01-01',NULL);");
}
