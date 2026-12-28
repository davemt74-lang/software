<?php
declare(strict_types=1);

// Disposable native storage only. Never bootstrap a configured Cloud installation.
if (PHP_SAPI!=='cli' || function_exists('db')) throw new LogicException('Use a fresh CLI process.');
require __DIR__.'/specialist-soul-v5.php';
require __DIR__.'/initiative-scope-ready-v1.php';
require __DIR__.'/specialist-controls-v5.php';
require __DIR__.'/initiative-live-route-v5.php';
require __DIR__.'/delivery-sources-v5.php';
require __DIR__.'/connected-sources-v5.php';
foreach (['specialist-events-v1','agent-specialist-work-cycle-v1','agent-initiative-specialist-evidence-v1',
    'agent-owner-experience-v6','agent-coordination-sources-v1','agent-discovery-schema-v1','agent-specialist-apps-v5',
    'agent-development-v1','production-workspace-v1','production-cut-inputs-v5','agent-specialist-creative-v5',
    'agent-specialist-delivery-v5','agent-specialist-business-v5','advertising-campaigns-v1',
    'profile-commerce-refund-requests-v1100','agent-commerce-v800','agent-initiative-transcripts-v1',
    'coding-canvas-jobs-v1','coding-canvas-command-grants-v1'] as $file) {
    require_once dirname(__DIR__,2).'/includes/'.$file.'.php';
}
$one['role']='admin';
$definitions=vp3_specialist_catalog_v1();
foreach($definitions as $id=>$definition)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
vp3_agent_memory_scope_set_current_v410(1,17);
$binding=vp3_initiative_policy_v1($one,17);
$scope=vp3_role_scope_v3($one,$binding);
// The general image fixture supplies only the project identity. A real
// unassigned production task also makes Video verify cut dependencies.
$pdo->exec('ALTER TABLE video_editor_projects ADD COLUMN title TEXT;
    ALTER TABLE video_editor_projects ADD COLUMN settings_json TEXT;
    ALTER TABLE video_editor_projects ADD COLUMN timeline_json TEXT');
vp3_specialist_events_install_v1($pdo);
vp3_discovery_install_v1($pdo);
if(!defined('VP3_TRIAL_RECOVERY_V7'))require __DIR__.'/business-profile-v5.php';
require __DIR__.'/business-orders-v5.php';
require __DIR__.'/business-placement-v5.php';
require __DIR__.'/venue-transcript-v5.php';
require __DIR__.'/venue-practice-v5.php';
require __DIR__.'/video-shot-v5.php';
delivery_setup_v5($pdo);
connected_setup_v5($pdo);
$pdo->exec("CREATE TABLE agent_compute_preferences(user_id INTEGER PRIMARY KEY,preference TEXT);
    CREATE TABLE agent_compute_overrides(user_id INTEGER,agent_id INTEGER,preference TEXT);
    INSERT INTO agent_compute_preferences VALUES(1,'vp3_cloud')");
vp3_dev_install_v1($pdo);
vp3_dev_set_mode_v1($pdo,$one,'outline',0);
[$watched,$planned]=delivery_sources_v5($pdo,$one);
putenv('VP3_AGENT_DEVELOPMENT_BASE_SHA='.str_repeat('a',40));
vp3_dev_create_v1($pdo,$one,'Illustrate the wait for a slow source.',1,170,static fn()=>['ok'=>false]);
require __DIR__.'/delivery-annotations-v5.php';
connected_property_v5($pdo,1);
connected_design_v5($pdo,$one,false);
connected_arrival_v5($pdo);
connected_reference_v5($pdo);
vp3_coding_canvas_schema_v1($pdo);
vp3_coding_canvas_command_grants_install_v1($pdo);
$pdo->exec("DELETE FROM agent_activity_state");

require __DIR__.'/coordination-records-v7.php';
function canvas_pipeline_check(bool $ok,string $message):void {
    if(!$ok)throw new RuntimeException($message);
}
foreach(['agent-connection-gmail-inbox-initial-v1','agent-connection-gmail-inbox-status-v1','agent-email-triage-v1',
    'agent-email-running-report-v1','phone-recording-pipeline-v1','agent-scheduling-v430'] as $file)
    require_once dirname(__DIR__,2).'/includes/'.$file.'.php';
$pdo->exec("CREATE TABLE agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY,conversation_id INTEGER UNIQUE);
    INSERT INTO agent_main_feeds_v1 VALUES(1,170)");
coordination_fixture_calendar($pdo);
coordination_fixture_gmail_setup($pdo,$one,false,17,170,true);
$pdo->exec("CREATE TABLE phone_cloud_numbers_v100(id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_id INTEGER,provider TEXT);
    INSERT INTO phone_cloud_numbers_v100 VALUES(1,1,17,'twilio');
    INSERT OR REPLACE INTO package_entitlements VALUES(1,'phone.numbers',1,1,NULL),(1,'phone.voice',1,NULL,NULL)");
require_once dirname(__DIR__,2).'/includes/phone-workspace-v1.php';
$pdo->exec("CREATE TABLE phone_sms_assignment_migrations_v111(id INTEGER);
    INSERT INTO phone_sms_assignment_migrations_v111 VALUES(1);
    CREATE TABLE phone_sms_threads_v110(phone_number_id INTEGER,owner_user_id INTEGER,agent_id INTEGER,contact_e164 TEXT,
        UNIQUE(phone_number_id,owner_user_id,agent_id,contact_e164))");
vp3_phone_workspace_ensure_schema_v1($pdo);
vp3_phone_recording_ensure_schema_v1($pdo);
$pdo->exec("CREATE TABLE artist_transcript_folders_v177(id INTEGER PRIMARY KEY,created_by_user_id INT,folder_name TEXT,sort_order INT,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP);
    ALTER TABLE knowledge_items ADD COLUMN title TEXT;
    ALTER TABLE knowledge_items ADD COLUMN description TEXT;
    ALTER TABLE knowledge_items ADD COLUMN mime_type TEXT;
    ALTER TABLE knowledge_items ADD COLUMN file_size INT;
    ALTER TABLE knowledge_items ADD COLUMN updated_at DATETIME");
$appId='7f000000-0000-4000-8000-000000000001';
$code=['html'=>'<main>Work</main>','css'=>'','js'=>''];
$saved=vp3_coding_canvas_save_draft_v1($pdo,$one,17,170,$appId,'Rehearsal board',$code,
    ['tasks'=>[['id'=>'s1','title'=>'Check venue','status'=>'open','priority'=>'normal']]],commands:['app-data']);
vp3_coding_canvas_mark_tested_v1($pdo,$one,17,$appId,1,$saved['state']['revision']);
vp3_coding_canvas_activate_v1($pdo,$one,17,$appId,1,null);
$app=vp3_coding_canvas_require_row_v1($pdo,1,17,$appId);
$grant=vp3_coding_canvas_command_settings_v1($pdo,$app);
vp3_coding_canvas_commands_save_v1($pdo,$one,17,170,$appId,[
    'app_data'=>['app_access'=>false,'specialist_review'=>true],
    'gmail'=>['app_access'=>false,'specialist_review'=>false,'scope'=>null]],$grant['revision']);

$pdo->exec("ALTER TABLE users ADD COLUMN email TEXT;
    ALTER TABLE users ADD COLUMN avatar_path TEXT;
    UPDATE users SET email='owner' || id || '@example.invalid'");

// The test account has an empty publication history. Use the actual reader including its
// independent catalog check. Never replace an unconfigured catalog with invented coverage.
$pdo->exec("CREATE TABLE agent_commerce_promotions_v1(id TEXT PRIMARY KEY,owner_user_id INTEGER,product_id INTEGER,
    agent_id INTEGER,conversation_id INTEGER,publication_revision INTEGER,public_key TEXT,status TEXT);
    CREATE TABLE agent_promotion_publications_v1(publication_id TEXT PRIMARY KEY,promotion_id TEXT,
    owner_user_id INTEGER,product_id INTEGER,agent_id INTEGER,conversation_id INTEGER)");
if(defined('VP3_TRIAL_RECOVERY_V7')){
    require __DIR__.'/autonomous-inputs-v7.php';
    $pendingEvent7=trial_profile_start_v7($pdo);
    require __DIR__.'/autonomous-office-v7.php';
    trial_office_v7($pdo);
    trial_github_setup_v7($pdo);
    trial_site_setup_v7($pdo);
}
$secondary=vp3_initiative_policy_v1($two,19);
foreach([$one,$two] as $owner){
    vp3_agent_memory_scope_set_current_v410($owner['id'],$owner['id']===1?17:19);
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$owner);
    // Existing deadlines at entry. All post-start times come from the host.
    vp3_specialist_cycle_tick_v1($pdo,$owner,$owner['id']===1?$binding:$secondary,time()-301);
    $pdo->commit();
}

vp3_agent_memory_scope_set_current_v410(1,17);
