<?php
declare(strict_types=1);

// Real controller, watch/incident services, private route choices and native binding.
// Only the legacy bootstrap and provider GETs are isolated; no carrier/model is invoked.
define('VP3_GITHUB_NATIVE_PHONE_FIXTURE_V1',true);
require __DIR__.'/agent-github-watches-http-v1.php';
require_once $source.'/includes/subscription-schema.php';
require_once $source.'/includes/subscription-entitlements-v340.php';
require_once $source.'/includes/subscription-access.php';
require_once $source.'/includes/agent-operator-owner-github-v1.php';
require_once $source.'/includes/agent-scheduling-v430.php';
require_once __DIR__.'/phone-call-window-v1.php';
$pdo->sqliteCreateFunction('NOW',static fn():string=>gmdate('Y-m-d H:i:s'));

function table_exists(string $table):bool
{
    $q=db()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);return $q->fetchColumn()!==false;
}
function column_exists(string $table,string $column):bool{return schema_metadata_column_exists(db(),$table,$column);}

if(!setting('fixture_github_escalations_installed','')){
    $pdo->exec("ALTER TABLE users ADD COLUMN password_hash TEXT NOT NULL DEFAULT 'isolated-owner-password';
        CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,display_name TEXT,is_active INTEGER,
            is_profile_agent INTEGER DEFAULT 0,retired_at TEXT NULL,agent_role TEXT DEFAULT 'personal');
        INSERT INTO user_agents(id,owner_user_id,display_name,is_active) VALUES(7,1,'Release Agent',1),(8,1,'Other Agent',1),(9,2,'Foreign Agent',1),(10,1,'Public Profile Agent',1),(12,1,'Retired Agent',1);
        UPDATE user_agents SET is_profile_agent=1 WHERE id=10;
        UPDATE user_agents SET retired_at='2026-01-01' WHERE id=12;
        ALTER TABLE chat_conversations ADD COLUMN user_agent_id INTEGER NULL;
        ALTER TABLE chat_conversations ADD COLUMN title TEXT NOT NULL DEFAULT '';
        ALTER TABLE chat_conversations ADD COLUMN updated_at TEXT NOT NULL DEFAULT '2026-01-01 00:00:00';
        ALTER TABLE chat_conversations ADD COLUMN team_workspace_id INTEGER NULL;
        ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER NOT NULL DEFAULT 0;
        INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(11,1,7,'Release triage'),(12,1,7,'Shared conversation'),(13,1,8,'Other private conversation'),(14,1,NULL,'Main private conversation'),(15,1,10,'Profile conversation'),(21,2,9,'Foreign private conversation');
        UPDATE chat_conversations SET is_shared=1 WHERE id=12;
        CREATE TABLE chat_messages(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INTEGER,user_id INTEGER,role TEXT,message TEXT,context_json TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE user_data_policies(owner_user_id INTEGER,resource_type TEXT,resource_id TEXT,audience_scope TEXT,owner_agents_allowed INTEGER,profile_agent_allowed INTEGER,stonefellow_shared INTEGER);
        CREATE TABLE user_agent_data_rules(agent_id INTEGER,resource_type TEXT,resource_id TEXT,access_mode TEXT);
        CREATE TABLE agent_memory_items(user_id INTEGER,memory_type TEXT,subject TEXT,is_active INTEGER,metadata_json TEXT);
        CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER);
        CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER NULL,metadata_json TEXT NULL,PRIMARY KEY(package_id,capability_key));
        CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,package_id INTEGER,status TEXT,starts_at TEXT,ends_at TEXT NULL);
        CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER NULL,status TEXT,starts_at TEXT,ends_at TEXT NULL);
        INSERT INTO subscription_packages VALUES(1,'fixture','Isolated phone fixture','Fixture',100,0,0,0,1,1);
        INSERT INTO package_entitlements VALUES(1,'phone.numbers',1,3,NULL),(1,'phone.voice',1,NULL,NULL),(1,'phone.sms',1,NULL,NULL),(1,'main_ai.access',1,NULL,NULL),(1,'transcription.access',1,NULL,NULL);
        INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(1,1,'active','2020-01-01 00:00:00');
        CREATE TABLE phone_cloud_numbers_v100(id INTEGER PRIMARY KEY,provider TEXT,provider_sid TEXT,phone_e164 TEXT,owner_user_id INTEGER,agent_id INTEGER,status TEXT,voice_enabled INTEGER,sms_enabled INTEGER);
        CREATE TABLE phone_sms_threads_v110(id INTEGER PRIMARY KEY,owner_user_id INTEGER,phone_number_id INTEGER,agent_id INTEGER,contact_e164 TEXT,UNIQUE(phone_number_id,owner_user_id,agent_id,contact_e164));
        CREATE TABLE phone_sms_assignment_migrations_v111(id INTEGER PRIMARY KEY);
        INSERT INTO phone_sms_assignment_migrations_v111 VALUES(1);
        CREATE TABLE user_calendar_events(id INTEGER PRIMARY KEY AUTOINCREMENT,owner_user_id INTEGER,created_by_user_id INTEGER,created_by_agent_id INTEGER,title TEXT,description TEXT,location TEXT DEFAULT '',
            start_at_utc TEXT,end_at_utc TEXT,timezone TEXT,all_day INTEGER DEFAULT 0,recurrence TEXT DEFAULT 'none',agent_notifications INTEGER DEFAULT 0,source TEXT,source_reference TEXT,status TEXT,cancelled_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE phone_voice_calls_v130(id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_id INTEGER,phone_number_id INTEGER,provider_call_sid TEXT,caller_e164 TEXT,state TEXT,created_at TEXT)");
    foreach(['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table)$pdo->exec('CREATE TABLE '.$table.'(id INTEGER PRIMARY KEY)');
    vp3_phone_workspace_ensure_schema_v1($pdo);
    VP3OperatorOwnerPhoneV1::install($pdo);
    vp3_operator_auto_call_ensure_schema_v1($pdo);
    vp3_phone_recording_ensure_schema_v1($pdo);
    vp3_specialist_management_ensure_schema_v1($pdo);
    vp3_github_escalations_install_v1($pdo);
    $pdo->prepare("INSERT INTO phone_cloud_numbers_v100 VALUES(1,'twilio',?,'+16025550101',1,7,'active',1,1),(2,'twilio',?,'+16025550102',2,9,'active',1,1),(3,'twilio',?,'+16025550103',1,8,'active',1,1)")
        ->execute(['PN'.str_repeat('b',32),'PN'.str_repeat('c',32),'PN'.str_repeat('d',32)]);
    $pdo->exec('INSERT INTO phone_browser_numbers_v1 VALUES(1,1,7,1,1),(2,2,9,1,1),(3,1,8,1,1)');
    $owner=$pdo->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $_SESSION=['user_id'=>1,'auth_password_fingerprint'=>hash('sha256','1:'.$owner['password_hash'])];
    VP3OperatorOwnerPhoneV1::saveNumber($pdo,$owner,['phone_e164'=>'+16025550100','expected_revision'=>'0'],time()-7200);
    // Unrelated Chat Canvas updates remain off; GitHub enrollment is separate explicit consent.
    VP3OperatorOwnerPhoneV1::savePreferences($pdo,$owner,['expected_revision'=>'1','update_scope'=>'important','max_calls_per_day'=>'2','min_gap_minutes'=>'240','max_duration_seconds'=>'180']+vp3_phone_fixture_call_window_v1(time()),time()-7100);
    foreach([7,8] as $agent)vp3_phone_recording_save_policy_v1($pdo,$owner,$agent,['enabled'=>true,'retain_audio'=>true,'transcribe'=>true,'analyze'=>false]);
    $policy=vp3_github_setting_v1($pdo,vp3_github_policy_key_v1(1));$policy['agent_read']=true;
    vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
    $pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['fixture_github_escalations_installed','1']);
}

/** Produce real committed watch evidence/incident transitions from fixed GitHub GET responses. */
function github_escalation_fixture_observe_v1(string $watchId,string $outcome='failure'):array
{
    $pdo=db();$pdo->prepare('UPDATE agent_github_watches_v1 SET next_due_epoch=?,retry_until=0 WHERE id=?')->execute([time()-1,$watchId]);
    $http=static function(string $path,string $token,int $timeout)use($outcome):array{
        $response=vp3_dev_pr_http_v1($path,$token,$timeout);
        if(str_contains($path,'/check-runs'))foreach($response['body']['check_runs'] as &$check){$check['status']='completed';$check['conclusion']=$outcome==='failure'?'failure':'success';}unset($check);
        if(str_contains($path,'/actions/runs'))foreach($response['body']['workflow_runs'] as &$run){$run['status']='completed';$run['conclusion']=$outcome==='failure'?'failure':'success';}unset($run);
        if($outcome==='merged'&&preg_match('~/pulls/\d+$~',$path)){$response['body']['merged']=true;$response['body']['state']='closed';}
        return $response;
    };
    return vp3_github_watch_tick_v1($pdo,null,$http);
}
