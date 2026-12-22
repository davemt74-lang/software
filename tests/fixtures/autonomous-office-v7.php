<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'||!defined('VP3_TRIAL_RECOVERY_V7'))throw new LogicException('Private test only.');

// Empty, readable ledgers are different from broken readers. Exercise the same
// permission checks and native queries as a configured owner with no new work.
function trial_office_v7(PDO $pdo):void
{
    if(!$pdo instanceof InitiativeScopePDO||$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'
        ||'sqlite:'.$pdo->query('PRAGMA database_list')->fetch()['file']!==getenv('VP3_IMAGE_TEST_DSN'))
        throw new LogicException('Private SQLite fixture required.');
    require_once __DIR__.'/meeting-prep-calendar-fixture.php';
    require_once dirname(__DIR__,2).'/includes/agent-scheduling-tools-v460.php';
    require_once dirname(__DIR__,2).'/includes/agent-reminders-v1.php';
    require_once dirname(__DIR__,2).'/includes/agent-task-lists-v1.php';
    vp3_test_meeting_prep_schema_v1($pdo);
    reminder_schema_v1($pdo);
    vp3_task_lists_schema_v1($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_scheduling_schedules(id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_id INTEGER,timezone TEXT,is_active INTEGER,is_default INTEGER);
        CREATE TABLE IF NOT EXISTS agent_scheduling_event_types(id INTEGER PRIMARY KEY,schedule_id INTEGER,is_active INTEGER,sort_order INTEGER,title TEXT,minimum_notice_minutes INTEGER);
        CREATE TABLE IF NOT EXISTS agent_scheduling_availability(schedule_id INTEGER,event_type_id INTEGER,weekday INTEGER,start_minute INTEGER,end_minute INTEGER,is_active INTEGER);
        CREATE TABLE IF NOT EXISTS agent_scheduling_overrides(id INTEGER PRIMARY KEY,schedule_id INTEGER);
        CREATE TABLE IF NOT EXISTS agent_scheduling_bookings(id INTEGER PRIMARY KEY,owner_user_id INTEGER,status TEXT,start_at_utc TEXT,end_at_utc TEXT,
            event_title TEXT,location_value TEXT,organizer_timezone TEXT,source TEXT,schedule_id INTEGER,public_token TEXT,buffer_before_minutes INTEGER,buffer_after_minutes INTEGER);
        CREATE TABLE IF NOT EXISTS video_meeting_intelligence_state(meeting_id INTEGER PRIMARY KEY,last_live_source_hash TEXT,final_source_hash TEXT,handoff_source_hash TEXT);
        CREATE TABLE IF NOT EXISTS video_meeting_objectives(id INTEGER PRIMARY KEY,meeting_id INTEGER);
        CREATE TABLE IF NOT EXISTS video_meeting_notes(id INTEGER PRIMARY KEY,meeting_id INTEGER);
        CREATE TABLE IF NOT EXISTS agent_event_inbox(id INTEGER PRIMARY KEY,owner_user_id INTEGER,event_type TEXT,payload_json TEXT,occurred_at TEXT,received_at TEXT,source TEXT,verification_status TEXT);
        CREATE TABLE IF NOT EXISTS track_play_sessions(id INTEGER PRIMARY KEY,user_id INTEGER,track_id INTEGER,started_at TEXT,last_event_at TEXT,ended_at TEXT,last_position_seconds REAL,duration_seconds REAL,listened_seconds REAL,qualified_play INTEGER,completed INTEGER);
        CREATE TABLE IF NOT EXISTS agent_commerce_webhook_events_v800(id INTEGER PRIMARY KEY);
        CREATE TABLE IF NOT EXISTS agent_commerce_team_provider_v800(id INTEGER PRIMARY KEY);
        CREATE TABLE IF NOT EXISTS agent_commerce_audit_v800(id INTEGER PRIMARY KEY)");
    foreach([
        'user_agent_preferences'=>['user_id'=>'INTEGER PRIMARY KEY','onboarding_dismissed'=>'INTEGER','voice_preference'=>'TEXT','onboarding_step'=>'TEXT',
            'onboarding_draft_json'=>'TEXT','feature_interest_json'=>'TEXT','last_trial_notice_threshold'=>'INTEGER','last_trial_notice_at'=>'TEXT'],
        'agent_commerce_provider_connections_v800'=>['capabilities_json'=>'TEXT'],
        'agent_commerce_orders_v800'=>['fulfillment_ref_type'=>'TEXT'],
        'agent_commerce_order_items_v800'=>['fulfillment_ref_type'=>'TEXT'],
        'agent_commerce_payments_v800'=>['external_payment_id'=>'TEXT'],
        'agent_chat_archive'=>['id'=>'INTEGER','user_id'=>'INTEGER','conversation_id'=>'INTEGER','source_message_id'=>'INTEGER','role'=>'TEXT'],
    ] as $table=>$fields)profile_analytics_period_fixture_table_v1($pdo,$table,$fields);
    agent_commerce_recovery_ensure_schema_pa2($pdo);
    // Mirror the MySQL timestamp defaults missing from the SQLite Mission fixture.
    $pdo->exec("UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP
        WHERE source_kind='cloud_mission' AND created_at='' AND updated_at=''");
}
