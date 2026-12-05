<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3) exit(1);
require $argv[1].'/includes/bootstrap.php';
require_once $argv[1].'/includes/agent-specialist-management-v1.php';
require_once $argv[1].'/includes/video-export-v1.php';
$pdo = db();
if ($argv[2] === 'install') {
    // Both fixtures can reach the export API so the test exercises its own owner boundary.
    $pdo->exec("UPDATE users SET role='admin' WHERE id IN (1,2)");
    $pdo->exec("INSERT INTO role_permissions VALUES ('admin','chat.access'),('admin','account.access'),('admin','agent_brain.access')");
    // Owner review reminders use the real persisted notification feed.
    $pdo->exec('CREATE TABLE notifications(id INTEGER PRIMARY KEY,user_id INTEGER,type TEXT,title TEXT,body TEXT,target_url TEXT,source_type TEXT,source_id INTEGER,is_read INTEGER DEFAULT 0,created_at TEXT DEFAULT CURRENT_TIMESTAMP,read_at TEXT)');

    $pdo->exec('CREATE TABLE user_media_assets(id INTEGER PRIMARY KEY,user_id INTEGER,media_type TEXT,title TEXT,mime_type TEXT,file_path TEXT,file_size INTEGER,duration_seconds REAL,source TEXT,metadata_json TEXT,created_at TEXT,updated_at TEXT)');
    $pdo->exec('CREATE TABLE video_editor_projects(id INTEGER PRIMARY KEY,user_id INTEGER,title TEXT,settings_json TEXT,timeline_json TEXT,created_at TEXT,updated_at TEXT)');
    $pdo->exec("INSERT INTO video_editor_projects VALUES(1,1,'Interview','{}','[]',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
        (2,2,'Foreign project','{}','[]',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    $pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
    $pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
    $pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status TEXT,starts_at TEXT,ends_at TEXT,current_period_start TEXT,current_period_end TEXT,package_snapshot_json TEXT,period_sequence INTEGER)');
    $pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
    foreach (['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table) {
        $pdo->exec('CREATE TABLE '.$table.'(id INTEGER PRIMARY KEY)');
    }
    vp3_specialist_management_ensure_schema_v1($pdo);
    vp3_video_export_install_v1($pdo);
    require_once $argv[1].'/includes/production-desk-v1.php';
    $production=str_repeat('a',32);$story=str_repeat('b',32);
    vp3_desk_q_v1($pdo,"INSERT INTO vp3_productions_v1 VALUES(?,2,'Interview production','',NULL,'active',1,1,1)",[$production]);
    vp3_desk_q_v1($pdo,"INSERT INTO vp3_production_members_v1 VALUES(?,1,'contributor',1,1)",[$production]);
    vp3_desk_call_v1($pdo,2,'story_create',['production_id'=>$production,'id'=>$story,'operation_id'=>str_repeat('c',32),
        'title'=>'Interview story','note'=>'','shared'=>true,'folder_id'=>null],static fn()=>true);
} else {
    $user = $pdo->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $state = vp3_specialist_management_state_v1($pdo,$user);
    vp3_specialist_management_update_v1($pdo,$user,'video',$state['revision'],['enabled'=>true]);
}
