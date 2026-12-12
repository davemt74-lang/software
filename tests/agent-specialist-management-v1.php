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
require dirname(__DIR__).'/includes/subscription-schema.php';
require dirname(__DIR__).'/includes/subscription-entitlements-v340.php';
require dirname(__DIR__).'/includes/subscription-access.php';
require dirname(__DIR__).'/includes/agent-specialist-management-v1.php';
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

$before = $pdo->query('SELECT total_changes()')->fetchColumn();
$legacy = vp3_specialist_management_state_v1($pdo, sm_user(1));
sm_check(!$legacy['ready'] && $legacy['origin'] === 'legacy', 'uninstalled storage preserves an explicit legacy compatibility view');
sm_check(sm_item($legacy,'profile')['active'] && sm_item($legacy,'gmail')['active'], 'existing profile and authorized optional specialists are not reset to new-user defaults');
sm_check(sm_item($legacy,'media')['activity_mode'] === 'on_request', 'an existing Media invitation opt-out is preserved');
sm_check(!sm_item($legacy,'video')['enabled'] && sm_item($legacy,'video')['activity_mode']==='on_request', 'legacy accounts do not automatically enable the new Video add-on');
require_once dirname(__DIR__).'/includes/agent-specialist-runtime-v1.php';
sm_check(!vp3_specialist_runtime_access_v1($pdo,sm_user(1),'production',true)['allowed'], 'an older installation cannot schedule work for the new production specialist');
sm_check($pdo->query('SELECT total_changes()')->fetchColumn() === $before, 'state and access lookup perform no writes');
sm_reject(fn()=>vp3_specialist_management_update_v1($pdo,sm_user(1),'gmail',$legacy['revision'],['enabled'=>false]),503,'editing before explicit upgrade is unavailable');

vp3_specialist_management_ensure_schema_v1($pdo);
sm_check(vp3_specialist_management_schema_ready_v1($pdo), 'production schema installer creates usable SQLite tables');
sm_check(vp3_specialist_management_rollout_v1($pdo)['legacy_max_user_id'] === 3, 'rollout records the preexisting account boundary');
$interrupted = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$interrupted->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT);CREATE TABLE users(id INTEGER PRIMARY KEY);INSERT INTO users VALUES(1);CREATE TABLE agent_specialist_management_meta_v1(meta_key VARCHAR(48) PRIMARY KEY,meta_value TEXT)');
vp3_specialist_management_ensure_schema_v1($interrupted);
sm_check(vp3_specialist_management_schema_ready_v1($interrupted) && vp3_specialist_management_rollout_v1($interrupted)['legacy_max_user_id'] === 1,
    'an interrupted first installation with empty tables and no saved policy resumes');
$migration = vp3_specialist_management_migrate_existing_accounts_v1($pdo,2);
sm_check($migration['migrated'] === 2 && $migration['remaining'] === 1, 'explicit migration supports resumable batches');
$migration = vp3_specialist_management_migrate_existing_accounts_v1($pdo,2);
sm_check($migration['migrated'] === 1 && $migration['remaining'] === 0, 'migration resumes without resetting earlier accounts');
sm_check(vp3_specialist_management_migrate_existing_accounts_v1($pdo)['migrated'] === 0, 'migration is idempotent');
$legacy = vp3_specialist_management_state_v1($pdo,sm_user(1));
sm_check(!sm_item($legacy,'education')['enabled']&&sm_item($legacy,'education')['activity_mode']==='on_request',
    'Education is opt-in after an existing account upgrade');
$educationState=sm_save(1,'education',['enabled'=>true,'activity_mode'=>'on_request']);
sm_check(sm_item($educationState,'education')['active']&&$educationState['slots']['used']===$legacy['slots']['used']
    &&!vp3_specialist_runtime_access_v1($pdo,sm_user(1),'education',true)['allowed'],
    'Education works on request without spending an extra specialist slot or starting background work');
sm_save(1,'education',['activity_mode'=>'proactive']);
sm_check(vp3_specialist_runtime_access_v1($pdo,sm_user(1),'education',true)['allowed'],'Owner can allow proactive Education');
sm_save(1,'education',['enabled'=>false,'activity_mode'=>'on_request']);
$legacy=vp3_specialist_management_state_v1($pdo,sm_user(1));
sm_check(!sm_item($legacy,'video')['enabled'] && !sm_item($legacy,'video')['available'], 'migration does not grandfather a new paid Video slot');
sm_check($legacy['migration'] === 'preserved' && $legacy['slots']['legacy'], 'saved legacy access is clearly labeled');
sm_check(!sm_item(vp3_specialist_management_state_v1($pdo,sm_user(2)),'gmail')['available'], 'legacy migration does not grant product access to an unentitled account');
sm_check(sm_item(vp3_specialist_management_state_v1($pdo,sm_user(2)),'tasks')['activity_mode'] === 'on_request', 'an explicitly disabled existing Initiative policy stays on-request');
sm_check(!sm_item(vp3_specialist_management_state_v1($pdo,sm_user(3)),'development')['enabled'], 'Agent Development existing off mode is preserved even for an administrator');
sm_check(!sm_item($legacy,'development')['available'], 'a product package never grants the native administrator-only Development role');

$pdo->exec("INSERT INTO users VALUES(4,'member',1,1,1,1),(5,'member',1,1,1,1),(6,'member',1,1,1,1)");
$q->execute([4,2,gmdate('Y-m-d H:i:s',time()-100)]);
$q->execute([5,1,gmdate('Y-m-d H:i:s',time()-100)]);
vp3_specialist_management_ensure_schema_v1($pdo);
sm_check(vp3_specialist_management_rollout_v1($pdo)['legacy_max_user_id'] === 3, 'repeated upgrade never reclassifies new accounts as legacy');
$new = vp3_specialist_management_state_v1($pdo,sm_user(4));
sm_check(sm_active($new) === ['tasks','planning','research','brainstorm','curiosity'], 'new account starts with exactly five basic specialists');
sm_check(!sm_item($new,'profile')['enabled'] && !sm_item($new,'media')['enabled'], 'included Profile and Media require new-user selection');
sm_check(sm_item($new,'tasks')['activity_mode'] === 'proactive' && sm_item($new,'research')['activity_mode'] === 'proactive', 'new enabled specialists default to bounded proactive work discovery');
sm_check($new['slots']['limit'] === 1 && $new['slots']['used'] === 0, 'package has a configurable finite slot allowance');
sm_check(vp3_specialist_management_state_v1($pdo,sm_user(5))['slots']['limit'] === 0, 'new accounts never inherit legacy extra access from an unconfigured package');
sm_check(sm_active(vp3_specialist_management_state_v1($pdo,sm_user(6))) === [], 'base specialist defaults do not manufacture Main AI entitlement');

require_once dirname(__DIR__).'/includes/agent-specialist-operating-outline-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-starters-v1.php';
sm_check(count(vp3_specialist_operating_outline_v1('production')['sequence'])===3 && vp3_casual_starter_specialist_v1('casual:starter-production')==='production', 'production has an operating outline and a registered introduction');
$pdo->exec('CREATE TABLE vp3_productions_v1(id TEXT PRIMARY KEY,owner_user_id INTEGER)');
$pdo->exec('CREATE TABLE vp3_production_members_v1(production_id TEXT,user_id INTEGER,role TEXT)');
$pdo->exec("INSERT INTO vp3_productions_v1 VALUES('field-shoot',4)");
sm_check(sm_item(vp3_specialist_management_state_v1($pdo,sm_user(4)),'production')['rail_visible'] &&
    sm_item(vp3_specialist_management_state_v1($pdo,sm_user(4)),'production')['activity_mode']==='on_request','production owners receive the on-demand included rail without consuming an extra slot');
$pdo->exec("INSERT INTO vp3_production_members_v1 VALUES('field-shoot',5,'contributor')");
sm_check(sm_item(vp3_specialist_management_state_v1($pdo,sm_user(5)),'production')['rail_visible'],'shared production membership exposes the on-demand specialist');
sm_save(5,'production',['enabled'=>false]);
sm_check(!sm_item(vp3_specialist_management_state_v1($pdo,sm_user(5)),'production')['rail_visible'],'explicitly disabling the Production Specialist survives membership discovery');
$pdo->exec('DELETE FROM vp3_productions_v1');
$renamed = sm_save(4,'email',['display_name'=>'June']);
sm_check(sm_item($renamed,'gmail')['display_name'] === 'June' && sm_item($renamed,'gmail')['soul_role'] === 'email', 'email alias preserves canonical Gmail identity and Email Soul role');
sm_check(sm_item($renamed,'gmail')['generation'] === 0 && $renamed['slots']['used'] === 0, 'renaming an inactive specialist does not consume a slot or restart its generation');
$coding = sm_save(4,'coding',['enabled'=>true]);
sm_check($coding['slots']['used'] === 1 && sm_item($coding,'coding')['generation'] === 1, 'activation consumes one package slot and fences old jobs');
sm_reject(fn()=>sm_save(4,'gmail',['enabled'=>true]),409,'enabling an earlier catalog specialist cannot displace a later active selection when full');
sm_check(vp3_specialist_management_access_v1($pdo,sm_user(4),'coding')['allowed'], 'failed replacement preserves existing access');
$bundled = sm_save(4,'app-suggestions',['enabled'=>true]);
sm_check($bundled['slots']['used'] === 1 && sm_item($bundled,'app-suggestions')['active'], 'App Suggestions shares the Coding slot');
$oldRevision = $bundled['revision'];
$renamed = sm_save(4,'coding',['display_name'=>'Builder']);
sm_reject(fn()=>vp3_specialist_management_update_v1($pdo,sm_user(4),'coding',$oldRevision,['enabled'=>false]),409,'stale tabs cannot overwrite an account-wide change');
sm_check(sm_item($renamed,'coding')['generation'] === sm_item($bundled,'coding')['generation'], 'nickname edits do not invalidate admitted work');
sm_check(sm_item($renamed,'coding')['policy_revision'] === sm_item($bundled,'coding')['policy_revision'], 'nickname edits preserve the complete execution policy fence');
sm_save(4,'coding',['activity_mode'=>'on_request']);
sm_check(!vp3_specialist_management_access_v1($pdo,sm_user(4),'coding',true)['allowed'], 'an explicitly chosen on-request mode blocks background use');
sm_save(4,'coding',['activity_mode'=>'proactive']);
sm_check(vp3_specialist_management_access_v1($pdo,sm_user(4),'coding',true)['allowed'], 'proactive mode permits only the additional management gate');
sm_save(4,'coding',['enabled'=>false]);
sm_check(!vp3_specialist_management_access_v1($pdo,sm_user(4),'coding')['allowed'], 'disabled settings block direct management admission');
sm_check(vp3_specialist_management_state_v1($pdo,sm_user(4))['slots']['used'] === 1, 'the shared slot stays occupied while App Suggestions remains selected');
sm_save(4,'app-suggestions',['enabled'=>false]);
$gmail = sm_save(4,'gmail',['enabled'=>true]);
sm_check(sm_item($gmail,'gmail')['display_name'] === 'June', 'disable and slot replacement retain saved personalization');
sm_save(4,'profile',['enabled'=>true]);
sm_check(vp3_specialist_management_state_v1($pdo,sm_user(4))['slots']['used'] === 1, 'included Profile does not consume optional capacity');

// Real additive product grants; no package or quota changes are made by management.
$pdo->prepare("INSERT INTO user_entitlement_grants(user_id,capability_key,is_enabled,limit_value,status,starts_at) VALUES(4,'specialists.extra_slots',1,1,'active',?)")
    ->execute([gmdate('Y-m-d H:i:s',time()-100)]);
sm_check(vp3_specialist_management_state_v1($pdo,sm_user(4))['slots']['limit'] === 2, 'existing add-on grants compose with the package allowance');
$two = sm_save(4,'coding',['enabled'=>true]);
sm_check($two['slots']['used'] === 2, 'composed second slot can be used');
$grantPolicy = vp3_specialist_management_access_v1($pdo,sm_user(4),'coding')['entitlement_revision'];
$pdo->exec("UPDATE user_entitlement_grants SET status='revoked' WHERE user_id=4");
$pdo->prepare("INSERT INTO user_entitlement_grants(user_id,capability_key,is_enabled,limit_value,status,starts_at) VALUES(4,'specialists.extra_slots',1,1,'active',?)")
    ->execute([gmdate('Y-m-d H:i:s',time()-100)]);
sm_check(vp3_specialist_management_access_v1($pdo,sm_user(4),'coding')['entitlement_revision'] !== $grantPolicy,
    'revoke then a new equal-sized grant cannot replay work from the old grant identity');
$pdo->exec("UPDATE user_entitlement_grants SET status='revoked' WHERE user_id=4");
$down = vp3_specialist_management_state_v1($pdo,sm_user(4));
sm_check(sm_item($down,'gmail')['active'] && sm_item($down,'coding')['enabled'] && !sm_item($down,'coding')['active']
    && sm_item($down,'coding')['reason'] === 'slots_exceeded', 'downgrade retains deterministic selections and preserves surplus settings');
$pdo->exec("UPDATE package_entitlements SET limit_value=0 WHERE package_id=2 AND capability_key='specialists.extra_slots'");
sm_check(!vp3_specialist_management_access_v1($pdo,sm_user(4),'gmail')['allowed'], 'zero capacity never means unlimited');
$pdo->exec("UPDATE package_entitlements SET limit_value=NULL WHERE package_id=2 AND capability_key='specialists.extra_slots'");
sm_check(vp3_specialist_management_state_v1($pdo,sm_user(4))['slots']['limit'] === 0, 'blank member slot allowance cannot become unlimited');
$pdo->exec("UPDATE package_entitlements SET limit_value=2 WHERE package_id=2 AND capability_key='specialists.extra_slots'");
$policyBefore = vp3_specialist_management_access_v1($pdo,sm_user(4),'gmail')['policy_revision'];
$pdo->prepare("UPDATE package_entitlements SET metadata_json=? WHERE package_id=2 AND capability_key='specialists.extra_slots'")
    ->execute([json_encode(['specialist_policy_revision'=>str_repeat('b',64)])]);
sm_check(vp3_specialist_management_access_v1($pdo,sm_user(4),'gmail')['policy_revision'] !== $policyBefore,
    'administrator package-policy epochs invalidate previously admitted work');

$admin = vp3_specialist_management_admin_state_v1($pdo,sm_user(3));
$admin = vp3_specialist_management_admin_update_v1($pdo,sm_user(3),null,$admin['revision'],'gmail',false);
sm_check(vp3_specialist_management_access_v1($pdo,sm_user(4),'gmail')['reason'] === 'platform_disabled', 'platform off overrides user activation and package');
sm_check(!in_array('gmail',sm_active(vp3_specialist_management_state_v1($pdo,sm_user(4))),true), 'platform-disabled specialist leaves the active rail projection');
$admin = vp3_specialist_management_admin_update_v1($pdo,sm_user(3),null,$admin['revision'],'gmail',true);
sm_check(vp3_specialist_management_access_v1($pdo,sm_user(4),'gmail')['global_generation'] === 2, 'global disable and re-enable invalidate stale queued-work generations');
$accountAdmin = vp3_specialist_management_admin_state_v1($pdo,sm_user(3),4);
$accountAdmin = vp3_specialist_management_admin_update_v1($pdo,sm_user(3),4,$accountAdmin['revision'],'coding',false);
sm_check(vp3_specialist_management_access_v1($pdo,sm_user(4),'coding')['reason'] === 'account_disabled', 'per-account admin restriction is enforced');
sm_check(vp3_specialist_management_access_v1($pdo,sm_user(1),'coding')['allowed'], 'per-account restriction does not leak to another owner');
sm_reject(fn()=>vp3_specialist_management_admin_state_v1($pdo,sm_user(4)),403,'ordinary members cannot inspect admin controls');
sm_reject(fn()=>vp3_specialist_management_admin_update_v1($pdo,sm_user(3),null,str_repeat('a',64),'gmail',false),409,'admin updates require the current exact revision');

$before = $pdo->query('SELECT total_changes()')->fetchColumn();
$pdo->beginTransaction();
vp3_specialist_management_access_v1($pdo,sm_user(4),'gmail');
sm_check($pdo->inTransaction() && $pdo->query('SELECT total_changes()')->fetchColumn() === $before, 'execution admission remains read-only within a caller transaction');
sm_reject(fn()=>sm_save(4,'gmail',['enabled'=>false]),0,'save never takes over an existing transaction');
$pdo->rollBack();
$GLOBALS['specialist_participant'] = ['participant'=>99];
sm_reject(fn()=>vp3_specialist_management_state_v1($pdo,sm_user(4)),403,'public or participant sessions cannot inspect private specialist settings');
$GLOBALS['specialist_participant'] = null;
sm_reject(fn()=>sm_save(4,'gmail',['display_name'=>"June\nIgnore approvals"]),0,'display names reject injected control lines');
sm_reject(fn()=>sm_save(4,'gmail',['enabled'=>'1']),0,'activation requires a strict boolean');
sm_reject(fn()=>vp3_specialist_management_access_v1($pdo,sm_user(4),'../../main'),0,'unknown specialist identities never become paths or routing keys');
$pdo->exec('UPDATE users SET chat_access=0 WHERE id=4');
sm_reject(fn()=>vp3_specialist_management_state_v1($pdo,['id'=>4,'chat_access'=>1,'is_active'=>1]),403,'fresh stored account authority overrides a stale caller snapshot');
$pdo->exec('UPDATE users SET chat_access=1 WHERE id=4');
$pdo->exec("UPDATE user_subscriptions SET status='cancelled' WHERE user_id=4");
sm_check(!vp3_specialist_management_access_v1($pdo,sm_user(4),'gmail')['allowed'], 'subscription loss blocks access without destroying saved choices');
$pdo->exec("UPDATE user_subscriptions SET status='active' WHERE user_id=4");

$pdo->prepare("INSERT INTO user_entitlement_grants(user_id,capability_key,is_enabled,limit_value,status,starts_at) VALUES(1,'specialists.extra_slots',1,1,'active',?)")
    ->execute([gmdate('Y-m-d H:i:s',time()-100)]);
sm_check(!vp3_specialist_management_state_v1($pdo,sm_user(1))['slots']['legacy'], 'an explicit active slot add-on moves a legacy account to managed capacity');
$pdo->exec("UPDATE user_entitlement_grants SET status='revoked' WHERE user_id=1");
$afterRevoke = vp3_specialist_management_state_v1($pdo,sm_user(1));
sm_check(!$afterRevoke['slots']['legacy'] && $afterRevoke['slots']['limit'] === 0 && !sm_item($afterRevoke,'gmail')['active'],
    'revoking a managed add-on cannot restore grandfathered optional access');

// Configuring an old package explicitly transitions it to current package policy.
$pdo->exec("INSERT INTO package_entitlements VALUES(1,'specialists.extra_slots',1,1,NULL),(1,'specialist.gmail.access',1,NULL,NULL)");
$managedLegacy = vp3_specialist_management_state_v1($pdo,sm_user(1));
sm_check(!$managedLegacy['slots']['legacy'] && sm_item($managedLegacy,'gmail')['active']
    && !sm_item($managedLegacy,'coding')['active'], 'explicit package policy replaces only legacy commercial compatibility');
sm_check($managedLegacy['origin'] === 'legacy' && sm_item($managedLegacy,'media')['activity_mode'] === 'on_request', 'managed policy does not reset the old account defaults or native opt-out');

// Saved-record loss must not masquerade as a first visit or erase a denial.
foreach ([1,4] as $lostOwner) {
    sm_save($lostOwner,'gmail',['enabled'=>false]);
    $savedOwner = $pdo->query('SELECT * FROM agent_specialist_management_v1 WHERE owner_user_id='.$lostOwner)->fetch();
    $pdo->exec('DELETE FROM agent_specialist_management_v1 WHERE owner_user_id='.$lostOwner);
    sm_reject(fn()=>vp3_specialist_management_access_v1($pdo,sm_user($lostOwner),'gmail'),503,
        'a lost saved '.($lostOwner === 1 ? 'legacy' : 'new-account').' denial cannot become a default');
    if ($lostOwner === 1) sm_reject(fn()=>vp3_specialist_management_migrate_existing_accounts_v1($pdo),503,
        'resuming migration cannot reconstruct a lost saved owner record');
    $pdo->prepare('INSERT INTO agent_specialist_management_v1(owner_user_id,revision,origin,preferences_json,legacy_access_json,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?)')
        ->execute(array_values($savedOwner));
    sm_check(!vp3_specialist_management_access_v1($pdo,sm_user($lostOwner),'gmail')['allowed'],
        'restoring the saved record preserves its explicit denial');
}
$admin = vp3_specialist_management_admin_state_v1($pdo,sm_user(3));
vp3_specialist_management_admin_update_v1($pdo,sm_user(3),null,$admin['revision'],'gmail',false);
foreach (['global','owner:4'] as $lostScope) {
    $savedAdminQuery = $pdo->prepare('SELECT * FROM agent_specialist_management_admin_v1 WHERE scope_key=?');
    $savedAdminQuery->execute([$lostScope]); $savedAdmin = $savedAdminQuery->fetch(); $savedAdminQuery->closeCursor();
    $pdo->prepare('DELETE FROM agent_specialist_management_admin_v1 WHERE scope_key=?')->execute([$lostScope]);
    sm_reject(fn()=>vp3_specialist_management_access_v1($pdo,sm_user(4),'coding'),503,
        'a lost '.$lostScope.' administrator record cannot remove a saved restriction');
    sm_reject(fn()=>vp3_specialist_management_admin_update_v1($pdo,sm_user(3),$lostScope === 'global' ? null : 4,$savedAdmin['revision'],'gmail',true),503,
        'administrator save cannot recreate a lost '.$lostScope.' record');
    $pdo->prepare('INSERT INTO agent_specialist_management_admin_v1(scope_key,revision,rules_json,updated_epoch,updated_by) VALUES(?,?,?,?,?)')
        ->execute(array_values($savedAdmin));
}

$saved = $pdo->query("SELECT meta_value FROM agent_specialist_management_meta_v1 WHERE meta_key='rollout'")->fetchColumn();
$pdo->exec("DELETE FROM agent_specialist_management_meta_v1 WHERE meta_key='rollout'");
sm_reject(fn()=>vp3_specialist_management_state_v1($pdo,sm_user(1)),503,'missing rollout metadata never reclassifies all old accounts as new');
sm_reject(fn()=>vp3_specialist_management_ensure_schema_v1($pdo),503,'Database Upgrade cannot invent a new cutoff after rollout data loss');
sm_check((int)$pdo->query("SELECT COUNT(*) FROM agent_specialist_management_meta_v1 WHERE meta_key='rollout'")->fetchColumn() === 0,
    'a rejected rollout repair leaves the lost metadata untouched');
$pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([VP3_SPECIALIST_MANAGEMENT_INSTALL_KEY_V1]);
sm_reject(fn()=>vp3_specialist_management_ensure_schema_v1($pdo),503,
    'surviving saved records and witnesses prevent a new cutoff even if both installation markers are lost');
sm_check((int)$pdo->query("SELECT COUNT(*) FROM agent_specialist_management_meta_v1 WHERE meta_key='rollout'")->fetchColumn() === 0,
    'lost installation markers cannot reclassify newer accounts while saved policy survives');
$pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)')->execute([VP3_SPECIALIST_MANAGEMENT_INSTALL_KEY_V1,VP3_SPECIALIST_MANAGEMENT_V1]);
$pdo->prepare("INSERT INTO agent_specialist_management_meta_v1 VALUES('rollout',?)")->execute([$saved]);
$pdo->exec("UPDATE agent_specialist_management_v1 SET preferences_json='not json' WHERE owner_user_id=1");
sm_reject(fn()=>vp3_specialist_management_access_v1($pdo,sm_user(1),'gmail'),503,'malformed persisted settings fail closed');
$pdo->exec('DROP TABLE agent_specialist_management_v1');
$pdo->exec('DROP TABLE agent_specialist_management_admin_v1');
$pdo->exec('DROP TABLE agent_specialist_management_meta_v1');
$pdo->exec('DROP TABLE agent_specialist_management_jobs_v1');
sm_reject(fn()=>vp3_specialist_management_state_v1($pdo,sm_user(4)),503,'an installed deployment never regains legacy access when its management tables disappear');
sm_reject(fn()=>vp3_specialist_management_ensure_schema_v1($pdo),503,'Database Upgrade requires restoration after completed specialist storage is lost');
sm_check(!table_exists('agent_specialist_management_v1'),'a failed storage recovery never manufactures empty specialist tables');
echo 'AGENT_SPECIALIST_MANAGEMENT_V1=PASS checks='.$checks."\n";
