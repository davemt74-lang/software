<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/includes/subscription-schema.php';
require_once dirname(__DIR__,2).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__,2).'/includes/subscription-access.php';

/** Explicit isolated fixture setup; runtime requests use real SM1 reads/writes. */
function profile_owner_draft_specialist_fixture_v1(PDO $pdo,bool $enabled=false): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS subscription_packages(id INTEGER PRIMARY KEY,slug VARCHAR(100),name VARCHAR(100),description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS package_entitlements(package_id INTEGER,capability_key VARCHAR(100),is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key VARCHAR(100),is_enabled INTEGER,limit_value INTEGER,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME)');
    foreach(['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table)$pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.'(id INTEGER PRIMARY KEY)');
    foreach(['subscription_packages','package_entitlements','user_subscriptions','user_entitlement_grants'] as $table)$pdo->exec('DELETE FROM '.$table);
    foreach(['agent_specialist_management_v1','agent_specialist_management_admin_v1','agent_specialist_management_jobs_v1'] as $table)
        if(table_exists($table))$pdo->exec('DELETE FROM '.$table);
    $pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'vp3_specialist_saved_v1_%'");
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'profile-fixture','Profile fixture','Fixture',1000,0,0,0,1,1)");
    $pdo->exec("INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),(1,'profile_agent.access',1,NULL,NULL)");
    $pdo->exec("INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL)");
    vp3_specialist_management_ensure_schema_v1($pdo);
    profile_owner_draft_specialist_fixture_update_v1($pdo,$enabled);
}

function profile_owner_draft_specialist_fixture_update_v1(PDO $pdo,bool $enabled): void
{
    $owner=profile_user_row($pdo,1);
    $state=vp3_specialist_management_state_v1($pdo,$owner);
    vp3_specialist_management_update_v1($pdo,$owner,'profile',$state['revision'],['enabled'=>$enabled]);
}
