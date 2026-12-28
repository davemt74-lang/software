<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/includes/cloud-process-debug-v1.php';
require_once dirname(__DIR__).'/includes/annotated-health-v1.php';

function db(): PDO { return $GLOBALS['fixture']; }
function current_user(): array { return ['id'=>1]; }
function user_has_role(string $role): bool { return $role === 'admin' && !empty($GLOBALS['admin']); }
function has_permission(string $permission): bool { return in_array($permission, ['admin.access','account.access'],true); }
function vp3_extension_device_token_schema_ready_v2100(PDO $pdo): bool { return true; }
function vp3_research_schema_ready_v2060(PDO $pdo): bool { return false; }
function vp3_search_schema_ready_v2090(PDO $pdo): bool { return true; }
function gmail_email_capture_ready_v1(PDO $pdo): bool { return true; }
function health_expect(bool $yes,string $message): void {
    if (!$yes) throw new LogicException($message);
}

$fixture = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$fixture->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE users(id INTEGER PRIMARY KEY);
    CREATE TABLE extension_devices_v2000(extension_version TEXT, device_status TEXT, revoked_at TEXT);
    INSERT INTO extension_devices_v2000 VALUES
    ('22.26.1','active',NULL), ('22.26.0','active',NULL), ('23.0.0','active',NULL),
    ('sensitive example','active',NULL), ('22.26.1','active','yesterday'), ('23.0','revoked',NULL)");
$rows = [
    ['route'=>'api/search-v2090.php','status'=>429,'trace'=>'private-trace'],
    ['route'=>'api/browser-trust-v2080.php','action'=>'claim_create','status'=>503],
    ['route'=>'api/browser-trust-v2080.php','action'=>'preference','status'=>403],
    ['route'=>'api/annotated-onboarding-v1.php','status'=>200],
    ['route'=>'api/other.php','status'=>500]
];
health_expect(!Vp3CloudProcessV1::canView(), 'Non-admin diagnostics');
$admin = true;
health_expect(Vp3CloudProcessV1::canView(), 'Admin access');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1'] = ['user'=>1];
health_expect(!Vp3CloudProcessV1::canView(), 'Participant scope');
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
$state = vp3_annotated_health_v1($fixture, $rows);
health_expect(!$state['checks']['Usage controls'] && !$state['checks']['Onboarding'], 'Upgrade needed');
health_expect(!$state['checks']['Research and inbox'] && $state['checks']['Live rooms and search'], 'Distinct service availability');
health_expect($state['observed'] === 3 && $state['limited'] === 1 && $state['failed'] === 1, 'Mixed route traffic');
health_expect($state['devices'] === ['current'=>1,'update_available'=>1,'ahead'=>1,'unknown'=>1], 'Active device versions');
health_expect(!str_contains(json_encode($state),'private-trace') && !str_contains(json_encode($state),'sensitive example'), 'No identifiers in health');
$fixture->exec('DROP TABLE extension_devices_v2000;
    CREATE TABLE annotated_limits_v1 (subject_key,rate_scope,user_id,window_start,hit_count);
    CREATE TABLE annotated_onboarding_v1 (user_id,milestone,achieved_at)');
$state = vp3_annotated_health_v1($fixture, $rows);
health_expect($state['devices'] === null && !$state['checks']['Onboarding'] && !$state['checks']['Usage controls'], 'Missing keys or unreadable versions');
$fixture->exec('DROP TABLE annotated_limits_v1; DROP TABLE annotated_onboarding_v1');
foreach (['setup.php','upgrade.php'] as $path) {
    $source = file_get_contents(dirname(__DIR__).'/'.$path);
    foreach (['onboarding','limits'] as $part) {
        $install = "vp3_annotated_{$part}_install_v1";
        health_expect(str_contains($source,$install.'($pdo);'), 'Missing installer in '.$path);
        if ($path === 'upgrade.php') health_expect(str_contains($source,"vp3_annotated_{$part}_ready_v1".'($schemaConnection)'), 'Incomplete upgrade check');
        $install($fixture);
    }
}
$before = $fixture->query('SELECT total_changes()')->fetchColumn();
$fixture->exec('PRAGMA query_only=ON');
$state = vp3_annotated_health_v1($fixture, $rows);
health_expect($state['checks']['Onboarding'] && $state['checks']['Usage controls'], 'Installed tables');
health_expect($before === $fixture->query('SELECT total_changes()')->fetchColumn(), 'Read-only health');
health_expect(!str_contains(file_get_contents(dirname(__DIR__).'/includes/bootstrap.php'), 'annotated-retention'), 'No request cleanup');
echo "Annotated admin access, readiness, version skew and read-only diagnostics passed\n";
