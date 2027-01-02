<?php
declare(strict_types=1);

// Execute the production upgrade page with isolated migration dependencies.
// Real PDO/SQLite and the production TV schema exercise the connection and readiness path.
$githubCallTables=['agent_github_escalation_policies_v1','agent_github_incidents_v1','phone_agent_github_call_requests_v1'];
$githubChatTables=['chat_github_watch_requests_v1','chat_github_watch_groups_v1','chat_github_watch_members_v1','chat_github_watch_outbox_v1'];
$reviewTables=['phone_call_guidance_uses_v1','phone_call_guidance_v1','phone_call_improvements_v1','phone_call_learning_v1','phone_call_strategies_v1','phone_call_reviews_v1','phone_call_review_actions_v1','phone_call_coaching_v1','phone_operator_decisions_v1'];
$newTables=['vp3_hardware_prototypes_v1','vp3_hardware_lab_records_v1','vp3_store_plans_v7','vp3_store_expenses_v7','vp3_store_signals_v7','vp3_hardware_versions_v6','vp3_store_bags_v6','vp3_store_packages_v6','vp3_store_cases_v6','vp3_store_refunds_v6','vp3_hardware_notices_v6','vp3_store_preferences_v6',...$reviewTables,'vp3_card_scan_emails','vp3_contact_followup_drafts','vp3_card_events','vp3_event_card_scans','vp3_contact_meeting_notes','vp3_companion_queue_views','vp3_contact_card_backs','vp3_companion_players','vp3_contact_cards','vp3_phone_test_tabs_v1','vp3_phone_test_runs_v1','vp3_hardware_builds_v1','vp3_hardware_sdk_events_v1','agent_motion_samples_v1','agent_task_lists_v1','agent_place_lists_v1','agent_place_list_items_v1','agent_trip_checklist_visits_v1','agent_trip_checklist_returns_v1','agent_task_research_questions_v1','agent_trip_list_offers_v1','agent_trip_list_dwell_v1','agent_place_list_phone_v1','agent_item_places_v1','agent_item_place_notice_v1','agent_task_research_interest_v1','agent_task_list_items_v1','agent_task_list_actions_v1','agent_participant_settings_v1','agent_participant_grants_v1','agent_participant_presence_v1','agent_participant_observers_v1','profile_chat_attachments_v1',
    'vp3_hardware_store_settings_v1','vp3_hardware_store_products_v1','vp3_hardware_store_carts_v1','vp3_hardware_store_orders_v1','vp3_hardware_store_events_v1','vp3_hardware_store_payments_v1','vp3_hardware_store_webhooks_v1',
    'vp3_hardware_owned_orders_v1','vp3_hardware_owned_units_v1','vp3_hardware_owned_events_v1',
    'profile_agent_handoff_owners_pa3','profile_agent_handoff_presence_pa3','profile_agent_handoff_conversations_pa3','profile_agent_handoff_turns_pa3','profile_agent_handoff_deliveries_pa3','profile_agent_handoff_operations_pa3',
    'profile_agent_response_settings_v1','profile_agent_owner_requests_v1',
    'profile_browser_voice_turns_v1','profile_browser_phone_events_v1','phone_browser_account_settings_v1','phone_return_schedules_v1','phone_callback_reminder_receipts_v1','phone_callback_dismissals_v1','phone_caller_name_settings_v1',
    'profile_visitor_reply_subscriptions_v1','profile_visitor_reply_events_v1','profile_visitor_reply_tokens_v1',
    'profile_visitor_reply_grants_v1','profile_visitor_reply_operations_v1','profile_visitor_reply_limits_v1','profile_visitor_reply_crm_links_v1',
    'profile_reply_followthrough_v1','profile_reply_followthrough_operations_v1',
    'profile_calls_pa3c','profile_call_slots_pa3c','profile_call_operations_pa3c','profile_call_deliveries_pa3c',
    'profile_call_assistance_pa3c','profile_call_research_pa3c',
    'profile_visitor_voices_pa4a','profile_speech_items_pa4a','profile_speech_attempts_pa4a','profile_visit_turns_v1','profile_visit_music_v1',
    'profile_attention_operations_pa4b','profile_attention_deliveries_pa4b','profile_event_projections_pa4b','profile_event_clock_activation_v1',
    'profile_conversation_checkouts_pa5','agent_product_launches_v1',
    'agent_promotion_publications_v1','agent_promotion_clicks_v1','agent_promotion_orders_v1',
    'vp3_youtube_watch_v1','vp3_youtube_playhead_v1','vp3_youtube_saved_playlists_v1','vp3_youtube_playlist_plays_v1',
    'vp3_initiative_youtube_playlist_v1','vp3_profile_canvases_v1','vp3_coding_canvas_image_permissions_v1','vp3_coding_canvas_image_requests_v1','vp3_coding_canvas_image_reuse_v1','vp3_coding_canvas_image_selections_v1','vp3_coding_canvas_image_selection_ops_v1','vp3_canvas_image_chat_v1','vp3_call_image_grants_v1','vp3_call_image_requests_v1','vp3_call_image_reviews_v1','vp3_call_image_review_actions_v1','vp3_call_image_followups_v1','vp3_call_visual_proposals_v1','vp3_call_app_requests_v1'];
$githubCiTables=['agent_github_ci_insights_v1','agent_github_releases_v1','agent_github_linked_plans_v1','homeserver_linked_release_evidence_v1'];
$newTables=array_merge($newTables,$githubCallTables,$githubChatTables,$githubCiTables);
$sharedListTables=['specialist_training_shopping_v1','agent_task_replacement_prefs_v1','agent_task_replacement_pickups_v1','agent_task_replacement_photos_v1','agent_task_replacements_v1','agent_task_phone_item_authors_v1','agent_task_list_settings_v4','agent_task_list_assignments_v4','agent_task_list_phone_prefs_v4','agent_task_list_reminders_v4','agent_task_list_events_v4'];
$newTables=array_merge($newTables,$sharedListTables);
$shotTables=['vp3_story_shot_lists_v1','vp3_story_shots_v1','vp3_shot_match_frames_v1','vp3_story_pickups_v1','vp3_story_pickup_chunks_v1','vp3_shot_take_frames_v1'];
$newTables=array_merge($newTables,$shotTables);
$eventTables=['vp3_specialist_events_v1','vp3_finding_deferrals_v1'];
$newTables=array_merge($newTables,$eventTables);
$newTables[]='vp3_video_rough_cut_saves_v1';
$newTables[]='vp3_video_exports_v1';
$newTables[]='vp3_video_export_chat_v1';
$tripTables=['vp3_phone_trip_guests_v1','vp3_phone_trip_stop_history_v1','vp3_trip_reply_settings_v1','vp3_trip_pickup_replies_v1','vp3_trip_stop_categories_v1','vp3_trip_place_reminders_v1'];
$newTables=array_merge($newTables,$tripTables);
require_once dirname(__DIR__).'/includes/task-list-followthrough-v4.php';
require_once dirname(__DIR__).'/includes/task-list-phone-shares-v3.php';
$roughCutDdl=file_get_contents(dirname(__DIR__).'/includes/agent-video-rough-cut-v1.php');
$roughCutStart=strpos($roughCutDdl,'function vp3_video_rough_cut_schema_v1(');
$roughCutEnd=strpos($roughCutDdl,'function vp3_video_rough_cut_ready_v1(',$roughCutStart);
eval(substr($roughCutDdl,$roughCutStart,$roughCutEnd-$roughCutStart));
$videoExportDdl=file_get_contents(dirname(__DIR__).'/includes/video-export-v1.php');
$videoExportStart=strpos($videoExportDdl,'function vp3_video_export_install_v1(');
$videoExportEnd=strpos($videoExportDdl,'function vp3_video_export_ready_v1(',$videoExportStart);
eval(substr($videoExportDdl,$videoExportStart,$videoExportEnd-$videoExportStart));
$deviceTables=['vp3_connected_devices_v1','vp3_device_pairings_v1','vp3_device_limits_v1','vp3_device_events_v1','vp3_device_commands_v1','vp3_product_profiles_v5','vp3_product_codes_v5','vp3_product_history_v5'];
$newTables=array_merge($newTables,$deviceTables,['vp3_desk_tasks_v1','vp3_desk_task_history_v1','vp3_desk_video_deliveries_v1','vp3_desk_video_reviews_v1','vp3_desk_video_revision_tasks_v1','vp3_desk_video_revision_signals_v1','vp3_desk_video_review_work_v1','vp3_desk_video_review_signals_v1']);
$partialSpeech=[
    'partial-phone-worker-scan'=>['vp3_phone_agent_ingestion_v1','scan_positions'],
    'partial-main-delivery-code'=>['vp3_main_receipts_v2','delivery_code'],
    'partial-main-receipt-source'=>['vp3_main_receipts_v2','source_ref'],
    'partial-trip-stop-queue'=>['vp3_phone_trip_stops_v1','queue_json'],
    'partial-production-task-state'=>['vp3_desk_tasks_v1','progress_state'],
    'partial-production-task-note'=>['vp3_desk_tasks_v1','progress_note'],
    'partial-hardware-store-details'=>['vp3_hardware_store_products_v1','details_json'],
    'partial-hardware-store-kit-items'=>['vp3_hardware_store_products_v1','kit_items_json'],
    'partial-motion-sample-hash'=>['agent_motion_samples_v1','sample_sha256'],
    'partial-app-chat-selection'=>['vp3_canvas_image_chat_v1','selection_token'],
    'partial-app-chat-permission'=>['vp3_canvas_image_chat_v1','permission_token'],
    'partial-call-images-enabled'=>['vp3_call_image_grants_v1','enabled'],
    'partial-call-images-phone'=>['vp3_call_image_grants_v1','enrollment_json'],
    'partial-call-images-delivery'=>['vp3_call_image_requests_v1','delivery_state'],
    'partial-call-images-notice'=>['vp3_call_image_requests_v1','notice_claimed'],
    'partial-call-images-reference-grant'=>['vp3_call_image_grants_v1','reference_enabled'],
    'partial-call-images-reference-proof'=>['vp3_call_image_requests_v1','reference_json'],
    'partial-call-images-parent'=>['vp3_call_image_requests_v1','parent_generation_id'],
    'partial-call-images-review-version'=>['vp3_call_image_requests_v1','review_revision'],
    'partial-call-images-review-input'=>['vp3_call_image_requests_v1','input_hash'],
    'partial-call-images-opened'=>['vp3_call_image_requests_v1','opened_epoch'],
    'partial-call-images-selected'=>['vp3_call_image_reviews_v1','selected_generation_id'],
    'partial-call-images-photo'=>['vp3_call_image_reviews_v1','reference_json'],
    'partial-call-images-followup-source'=>['vp3_call_image_followups_v1','source_hash'],
    'partial-call-images-followup-result'=>['vp3_call_image_followups_v1','result_json'],
    'partial-call-images-followup-project'=>['vp3_call_image_followups_v1','project_id'],
    'partial-call-images-visual-flag'=>['vp3_call_image_grants_v1','visual_suggestions'],
    'partial-call-images-app-flag'=>['vp3_call_image_grants_v1','apps_enabled'],
    'partial-call-images-app-phone-flag'=>['vp3_call_image_grants_v1','app_phone_enabled'],
    'partial-call-images-visual-state'=>['vp3_call_visual_proposals_v1','state'],
    'partial-call-images-app-delivery'=>['vp3_call_app_requests_v1','delivery_state'],
    'partial-call-images-app-notice'=>['vp3_call_app_requests_v1','notice_claimed'],
    'partial-call-images-action'=>['vp3_call_image_review_actions_v1','input_hash'],
    'partial-auto-greet'=>['team_user_presence','auto_greet_enabled'],
    'partial-profile-response-mode'=>['profile_agent_response_settings_v1','mode'],
    'partial-profile-owner-request'=>['profile_agent_owner_requests_v1','settled_at_ms'],
    'partial-profile-response-target'=>['profile_agent_response_settings_v1','target_seconds'],
    'partial-profile-response-reminder'=>['profile_agent_owner_requests_v1','response_followthrough_revision'],
    'partial-profile-voice-turn'=>['profile_browser_voice_turns_v1','speech_hash'],
    'partial-profile-phone-event'=>['profile_browser_phone_events_v1','recorded_at_ms'],
    'partial-profile-reply-consent'=>['profile_visitor_reply_subscriptions_v1','owner_contact_consent'],
    'partial-profile-reply-view'=>['profile_visitor_reply_events_v1','viewed_at_ms'],
    'partial-profile-reply-return'=>['profile_visitor_reply_tokens_v1','source_credential_hash'],
    'partial-profile-reply-grant'=>['profile_visitor_reply_grants_v1','auth_revision'],
    'partial-profile-reply-crm'=>['profile_visitor_reply_crm_links_v1','consent_version'],
    'partial-profile-reply-review'=>['profile_reply_followthrough_v1','source_identity'],
    'partial-profile-reply-review-operation'=>['profile_reply_followthrough_operations_v1','request_hash'],
    'partial-conversation-checkout-review'=>['profile_conversation_checkouts_pa5','product_snapshot_hash'],
    'partial-speech-voice'=>['profile_visitor_voices_pa4a','assignment_revision'],
    'partial-speech-source'=>['profile_speech_items_pa4a','source_hash'],
    'partial-visit-turn'=>['profile_visit_turns_v1','arrival_item_id'],
    'partial-visit-recording'=>['profile_visit_music_v1','recording_id'],
    'partial-speech-ticket'=>['profile_speech_attempts_pa4a','ticket_hash'],
    'partial-speech-receipt'=>['profile_speech_attempts_pa4a','provider_attempted'],
    'partial-attention-state'=>['agent_attention_items','state_revision'],
    'partial-attention-delivery'=>['profile_attention_deliveries_pa4b','source_hash'],
    'partial-projection-receipt'=>['profile_event_projections_pa4b','result_hash'],
    'partial-assistance-revision'=>['profile_call_assistance_pa3c','capture_revision'],
    'partial-assistance-research'=>['profile_call_research_pa3c','result_json'],
    'partial-profile-event-time'=>['profile_events','recorded_at_utc_ms'],
    'partial-profile-event-cutover'=>['profile_events','clock_legacy_token_v1'],
    'partial-promotion-native-context'=>['agent_promotion_clicks_v1','native_context_json_v1'],
    'partial-checkout-open-time'=>['agent_commerce_checkout_attempts_v800','opened_at_utc_ms'],
    'partial-canvas-edit-base'=>['vp3_coding_canvas_versions_v1','edit_base_revision'],
    'partial-canvas-edit-origin'=>['vp3_coding_canvas_versions_v1','edit_origin_revision'],
    'partial-canvas-edit-request'=>['vp3_coding_canvas_versions_v1','edit_request_id'],
    'partial-canvas-edit-hash'=>['vp3_coding_canvas_versions_v1','edit_request_hash'],
    'partial-canvas-workflow-report'=>['vp3_coding_canvas_versions_v1','workflow_result_json'],
    'partial-coding-response'=>['agent_workflow_runs','coding_provider_result_json'],
    'partial-canvas-image-automatic-triggers'=>['vp3_coding_canvas_image_permissions_v1','automatic_triggers_json'],
    'partial-canvas-image-timer-interval'=>['vp3_coding_canvas_image_permissions_v1','timer_interval_seconds'],
    'partial-canvas-image-trigger-kind'=>['vp3_coding_canvas_image_requests_v1','trigger_kind'],
    'partial-canvas-image-event-key'=>['vp3_coding_canvas_image_requests_v1','event_key_hash'],
    'partial-canvas-image-edit-grant'=>['vp3_coding_canvas_image_permissions_v1','edit_enabled'],
    'partial-canvas-image-reference'=>['vp3_coding_canvas_image_requests_v1','reference_json'],
    'partial-canvas-image-reuse-output'=>['vp3_coding_canvas_image_reuse_v1','output_hash'],
    'partial-canvas-image-reuse-grant'=>['vp3_coding_canvas_image_reuse_v1','grant_id'],
    'partial-canvas-image-reuse-version'=>['vp3_coding_canvas_image_permissions_v1','reuse_version'],
    'partial-canvas-image-choice-version'=>['vp3_coding_canvas_image_selections_v1','selection_version'],
    'partial-canvas-image-choice-json'=>['vp3_coding_canvas_image_selections_v1','selections_json'],
    'partial-canvas-image-choice-receipt-plan'=>['vp3_coding_canvas_image_selection_ops_v1','plan_hash'],
    'partial-canvas-image-choice-receipt-version'=>['vp3_coding_canvas_image_selection_ops_v1','committed_version'],
];
$phoneContactModes=['phone-contacts-old-get','phone-contacts-old-post','phone-contacts-new-post','phone-contacts-ready-get'];
$operatorPolicyModes=['operator-policy-old-get','operator-policy-old-post','operator-policy-ready-get'];
$ownerPhoneModes=['owner-phone-old-get','owner-phone-old-post','owner-phone-ready-get','owner-phone-preserve-post'];
// Exercise the real feature installers and readiness readers. A newly required
// private table must keep the upgrade control visible on an otherwise current host.
$musicModules=[
    ['music-session-v1.php','vp3_music_session_schema_v1','vp3_music_session_scope_v1','vp3_music_session_ready_v1'],
    ['agent-media-research-v1.php','vp3_media_research_schema_v1','vp3_media_research_fields_v1','vp3_media_research_ready_v1'],
    ['music-performance-v1.php','vp3_music_performance_schema_v1','vp3_music_performance_fields_v1','vp3_music_performance_ready_v1'],
    ['music-catalog-review-v1.php','music_catalog_review_schema_v1','music_catalog_review_fields_v1','music_catalog_review_ready_v1'],
    ['music-folder-v1.php','music_folder_schema_v1','music_folder_row_v1','music_folder_ready_v1'],
    ['music-intake-v1.php','music_intake_schema_v1','music_intake_fields_v1','music_intake_ready_v1'],
    ['music-stem-recovery-v1.php','music_stem_recovery_schema_v1','music_stem_recovery_json_v1','music_stem_recovery_ready_v1'],
];
$musicTables=[
    'music_sessions_v1'=>'receipt_json', 'music_session_requests_v1'=>'chat_hash',
    'media_research_saved_v1'=>'provenance_json', 'media_research_requests_v1'=>'request_hash',
    'music_performance_snapshots_v1'=>'review_nonce',
    'music_catalog_review_plans_v1'=>'receipt_json',
    'music_folder_links_v1'=>'token_hash','music_folder_files_v1'=>'message_id',
    'music_intake_sessions_v1'=>'receipt_json', 'music_stem_recovery_v1'=>'cleaned_at',
    'music_stem_recovery_operations_v1'=>'response_json',
];
$musicFaultModes=[];
foreach($musicTables as $table=>$column)foreach(['missing-get','missing-post','partial-get'] as $fault)
    $musicFaultModes['music-'.$table.'-'.$fault]=[$table,$column,$fault];
$musicModes=array_merge(['music-ready-get','music-preserve-post'],array_keys($musicFaultModes));
// Each provider gate must fail read-only first, then be repaired on the
// explicit POST. Only a reporting-only gap can skip the full migration.
$providerModes=[];
foreach([
    'catalog'=>'DROP TABLE music_provider_catalog_map_v1',
    'batches'=>'DROP TABLE music_hosting_batches_v1',
    'card'=>'ALTER TABLE music_hosting_cards_v1 RENAME COLUMN pending_catalog_json TO old_catalog_json',
    'connect'=>'DROP TABLE music_provider_bindings_v2',
    'reporting'=>'DROP TABLE music_provider_ops_receipts_v2',
] as $name=>$sql)foreach(['get','post'] as $verb)$providerModes["provider-$name-$verb"]=$sql;
if (!isset($argv[1])) {
    $modes=array_merge(['post', 'already-ready', 'missing-db', 'csrf', 'get', 'state-only', 'records-only', 'tv-only','lists-only','participants-only','complete-get','missing-orb-shape','missing-ai-service-usage','missing-coding-canvas','missing-replacement-pending-index','missing-operator-dispatch-index','missing-scene-due-index','missing-canvas-source-index'],array_map(fn($table)=>'missing-'.$table,$newTables),array_keys($partialSpeech),$phoneContactModes,$operatorPolicyModes,$ownerPhoneModes,$musicModes);
    array_push($modes,...array_keys($providerModes));
    $modes[]='missing-vp3_video_rough_cut_saves_v1';
    $modes[]='missing-vp3_video_exports_v1';
    foreach ($modes as $mode) {
        $command = escapeshellarg(PHP_BINARY).(php_ini_loaded_file() ? ' -c '.escapeshellarg(php_ini_loaded_file()) : '').' '.escapeshellarg(__FILE__).' '.escapeshellarg($mode);
        passthru($command, $status);
        if ($status !== 0) exit($status);
    }
    echo 'UPGRADE_DATABASE_CONNECTION=PASS ('.count($modes)." cases)\n";
    exit;
}

$mode = $argv[1];
$provider=isset($providerModes[$mode]);
$phoneContacts=in_array($mode,$phoneContactModes,true);
$operatorPolicies=in_array($mode,$operatorPolicyModes,true);
$ownerPhones=in_array($mode,$ownerPhoneModes,true);
$music=in_array($mode,$musicModes,true);
$fixture = new PDO('sqlite::memory:');
$fixture->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$fixture->exec("CREATE TABLE existing_content (value TEXT); INSERT INTO existing_content VALUES ('preserve me')");
// Legacy human CRM is an isolated dependency of this upgrade fixture. Its
// existing owner/contact/channel shape is required by the real reply readiness
// check; the new reply schema and CRM association installer remain production.
function upgrade_profile_reply_crm_dependencies(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_contacts(id INTEGER PRIMARY KEY AUTOINCREMENT,public_id VARCHAR(64) NOT NULL UNIQUE,owner_user_id INTEGER NOT NULL,vp3_user_id INTEGER NULL,name VARCHAR(120) NOT NULL,email VARCHAR(190) NOT NULL DEFAULT '',email_normalized VARCHAR(190) NOT NULL,phone VARCHAR(80) NOT NULL DEFAULT '',company VARCHAR(190) NOT NULL DEFAULT '',source VARCHAR(80) NOT NULL DEFAULT 'manual',status VARCHAR(40) NOT NULL DEFAULT 'active',lifecycle_stage VARCHAR(80) NOT NULL DEFAULT '',marketing_status VARCHAR(40) NOT NULL DEFAULT 'unknown',created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $columns=array_column($pdo->query('PRAGMA table_info(crm_contacts)')->fetchAll(PDO::FETCH_ASSOC),'name');
    if(!in_array('vp3_user_id',$columns,true))$pdo->exec('ALTER TABLE crm_contacts ADD COLUMN vp3_user_id INTEGER NULL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_contact_emails(id INTEGER PRIMARY KEY AUTOINCREMENT,contact_id INTEGER NOT NULL,email VARCHAR(190) NOT NULL,email_normalized VARCHAR(190) NOT NULL,label VARCHAR(80) NOT NULL DEFAULT '',is_primary INTEGER NOT NULL DEFAULT 0,verified_at TEXT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_contact_events_v1(id INTEGER PRIMARY KEY AUTOINCREMENT,owner_user_id INTEGER NOT NULL,contact_id INTEGER NOT NULL,event_type VARCHAR(80) NOT NULL,summary TEXT NOT NULL,source_kind VARCHAR(80) NOT NULL,source_id VARCHAR(190) NOT NULL,actor_type VARCHAR(40) NOT NULL,actor_user_id INTEGER NULL,occurred_at TEXT NOT NULL,metadata_json TEXT NOT NULL)");
}
if(!$phoneContacts)upgrade_profile_reply_crm_dependencies($fixture);
if($operatorPolicies){require dirname(__DIR__).'/includes/agent-operator-auto-call-schema-v1.php';if($mode==='operator-policy-ready-get')vp3_operator_auto_call_ensure_schema_v1($fixture);}
if($phoneContacts){
    // Exercise the production readiness and migration, rather than their generic
    // dependency stubs. Core CRM and platform ownership remain ordered fixtures.
    require dirname(__DIR__).'/includes/phone-caller-contacts-schema-v1.php';
    function upgrade_phone_contacts_core_fixture(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS crm_contacts(id INTEGER PRIMARY KEY AUTOINCREMENT,public_id VARCHAR(64) NOT NULL UNIQUE,name VARCHAR(120) NOT NULL,email VARCHAR(190) NOT NULL DEFAULT '',email_normalized VARCHAR(190) NOT NULL,phone VARCHAR(80) NOT NULL DEFAULT '',company VARCHAR(190) NOT NULL DEFAULT '',source VARCHAR(80) NOT NULL DEFAULT 'manual',status VARCHAR(40) NOT NULL DEFAULT 'active',lifecycle_stage VARCHAR(80) NOT NULL DEFAULT '',marketing_status VARCHAR(40) NOT NULL DEFAULT 'unknown',created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        if(!(int)$pdo->query('SELECT count(*) FROM crm_contacts')->fetchColumn())$pdo->exec("INSERT INTO crm_contacts(public_id,name,email_normalized,phone) VALUES('phone-contact-fixture','Existing phone contact','','+16025550122')");
    }
    function upgrade_phone_contacts_platform_fixture(PDO $pdo): void
    {
        $columns=array_column($pdo->query('PRAGMA table_info(crm_contacts)')->fetchAll(PDO::FETCH_ASSOC),'name');
        if(!in_array('owner_user_id',$columns,true))$pdo->exec('ALTER TABLE crm_contacts ADD COLUMN owner_user_id INTEGER NOT NULL DEFAULT 1');
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS crm_contacts_owner_email ON crm_contacts(owner_user_id,email_normalized)');
        upgrade_profile_reply_crm_dependencies($pdo);
    }
    function upgrade_phone_contacts_core_install(?PDO $connection=null): void
    {
        $connection??=$GLOBALS['fixture'];
        if($connection!==$GLOBALS['fixture'])throw new RuntimeException('Wrong CRM upgrade connection');
        upgrade_phone_contacts_core_fixture($connection);$GLOBALS['calls'][]='crm_v180_ensure_schema';
    }
    function upgrade_phone_contacts_platform_install(PDO $connection): void
    {
        if($connection!==$GLOBALS['fixture'])throw new RuntimeException('Wrong platform upgrade connection');
        upgrade_phone_contacts_platform_fixture($connection);$GLOBALS['calls'][]='campaigns_rewards_platform_ensure_schema_v100';
    }
    // Keep isolated fixture functions out of production installer source discovery.
    eval('function '.'crm_v180_ensure_schema'.'(?PDO $connection=null): void { upgrade_phone_contacts_core_install($connection); }');
    eval('function '.'campaigns_rewards_platform_ensure_schema_v100'.'(PDO $connection): void { upgrade_phone_contacts_platform_install($connection); }');
    if($mode!=='phone-contacts-new-post'){
        upgrade_phone_contacts_core_fixture($fixture);upgrade_phone_contacts_platform_fixture($fixture);
        if($mode==='phone-contacts-ready-get')vp3_phone_caller_contacts_ensure_schema_v1($fixture);
    }
}
require dirname(__DIR__).'/includes/tv-watching-v1.php';
require dirname(__DIR__).'/includes/agent-motion-training-v1.php';
require_once dirname(__DIR__).'/includes/hardware-builds-v1.php';
require_once dirname(__DIR__).'/includes/hardware-store-payments-v1.php';
require_once dirname(__DIR__).'/includes/hardware-owned-v1.php';
require_once dirname(__DIR__).'/includes/hardware-device-schema-v1.php';
require dirname(__DIR__).'/includes/coding-canvas-checks-schema-v1.php';
require_once dirname(__DIR__).'/includes/coding-canvas-recovery-v1.php';
require dirname(__DIR__).'/includes/coding-canvas-response-schema-v1.php';
require dirname(__DIR__).'/includes/coding-canvas-images-schema-v1.php';
$fixture->exec('CREATE TABLE agent_workflow_runs(id INTEGER PRIMARY KEY,goal TEXT)');
require_once dirname(__DIR__).'/includes/coding-canvas-recovery-v1.php';
$canvasDdl=file_get_contents(dirname(__DIR__).'/includes/coding-canvas-store-v1.php');
$canvasStart=strpos($canvasDdl,'function '.'vp3_coding_canvas_schema_v1(');
$canvasEnd=strpos($canvasDdl,'function '.'vp3_coding_canvas_authority_v1(',$canvasStart);
// Keep the real schema/readiness functions, with their source-schema dependency
// explicitly loaded rather than resolving a production __DIR__ inside eval.
$canvasSourceDdl=file_get_contents(dirname(__DIR__).'/includes/coding-canvas-source-v1.php');
$canvasSourceStart=strpos($canvasSourceDdl,'function '.'vp3_coding_canvas_source_schema_v1(');
$canvasSourceEnd=strpos($canvasSourceDdl,'function '.'vp3_coding_canvas_edit_context_v1(',$canvasSourceStart);
eval(substr($canvasSourceDdl,$canvasSourceStart,$canvasSourceEnd-$canvasSourceStart));
eval(preg_replace('/^\s*require_once\s+[^;]+;\R/m',"\n",substr($canvasDdl,$canvasStart,$canvasEnd-$canvasStart)));
$profileCanvasDdl=file_get_contents(dirname(__DIR__).'/includes/profile-canvases-v1.php');
$profileCanvasStart=strpos($profileCanvasDdl,'function '.'vp3_profile_canvases_install_v1(');
$profileCanvasEnd=strpos($profileCanvasDdl,'function '.'vp3_profile_canvas_version_v1(',$profileCanvasStart);
eval(substr($profileCanvasDdl,$profileCanvasStart,$profileCanvasEnd-$profileCanvasStart));
require dirname(__DIR__).'/includes/agent-reminders-v1.php';
require dirname(__DIR__).'/includes/chat-settings-v237.php';
require dirname(__DIR__).'/includes/profile-agent-handoff-pa3.php';
require_once dirname(__DIR__).'/includes/profile-agent-responses-v1.php';
require_once dirname(__DIR__).'/includes/profile-browser-voice-schema-v1.php';
require_once dirname(__DIR__).'/includes/profile-response-followthrough-v1.php';
require_once dirname(__DIR__).'/includes/profile-visitor-replies-schema-v1.php';
require_once dirname(__DIR__).'/includes/profile-visitor-replies-crm-v1.php';
require_once dirname(__DIR__).'/includes/profile-reply-followthrough-schema-v1.php';
require_once dirname(__DIR__).'/includes/profile-chat-attachments-v1.php';
require dirname(__DIR__).'/includes/profile-calls-pa3c.php';
require_once dirname(__DIR__).'/includes/profile-call-activity-pa3c.php';
require dirname(__DIR__).'/includes/profile-visitor-speech-pa4a.php';
require dirname(__DIR__).'/includes/profile-visit-music-v1.php';
require dirname(__DIR__).'/includes/profile-attention-pa4b.php';
require dirname(__DIR__).'/includes/profile-event-projection-pa4b.php';
require dirname(__DIR__).'/includes/profile-event-clock-v1.php';
require_once dirname(__DIR__).'/includes/agent-commerce-recovery-pa2.php';
require_once dirname(__DIR__).'/includes/initiative-product-launch-v1.php';
require_once dirname(__DIR__).'/includes/profile-promotion-attribution-v1.php';
require_once dirname(__DIR__).'/includes/agent-connection-youtube-playback-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-youtube-playlist-v1.php';
foreach(array_merge([['music-history-v1.php','vp3_music_history_columns_v1','vp3_music_history_timezone_v1']],$musicModules) as [$file,$startName,$endName]){
    $ddl=file_get_contents(dirname(__DIR__).'/includes/'.$file);
    $start=strpos($ddl,'function '.$startName.'(');$end=strpos($ddl,'function '.$endName.'(',$start);
    if($start===false||$end===false)throw new RuntimeException('Music upgrade fixture cannot locate production schema functions.');
    eval(substr($ddl,$start,$end-$start));
}
$fixture->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER); CREATE TABLE chat_messages(id INTEGER PRIMARY KEY)');
require_once dirname(__DIR__).'/includes/agent-operator-owner-phone-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-escalations-schema-v1.php';
require_once dirname(__DIR__).'/includes/chat-github-watches-schema-v1.php';
require_once dirname(__DIR__).'/includes/github-ci-insights-schema-v1.php';
require_once dirname(__DIR__).'/includes/github-release-schema-v1.php';
require_once dirname(__DIR__).'/includes/github-release-coordination-schema-v1.php';
// The legacy connection DDL is MySQL-only. Keep that dependency isolated while
// executing its actual GitHub schema hooks against this shared PDO.
// Removing the canonical hook must fail this page journey, not be masked by a stub.
function agent_connections_install_v1(PDO $connection): void
{
    if($connection!==$GLOBALS['fixture'])throw new RuntimeException('Wrong connection upgrade connection');
    $ddl=file_get_contents(dirname(__DIR__).'/includes/agent-connections-v1.php');
    $start=strpos($ddl,'function agent_connections_install_v1(');
    $end=$start===false?false:strpos($ddl,"\nfunction ",$start+1);
    if($start===false||$end===false)throw new RuntimeException('Cannot locate the canonical connection installer.');
    $body=substr($ddl,$start,$end-$start);
    foreach(['agent-github-escalations-schema-v1.php'=>'vp3_github_escalations_install_v1','chat-github-watches-schema-v1.php'=>'vp3_chat_github_watches_install_v1','github-ci-insights-schema-v1.php'=>'vp3_github_ci_install_v1','github-release-schema-v1.php'=>'vp3_github_releases_install_v1','github-release-coordination-schema-v1.php'=>'vp3_github_linked_install_v1'] as $file=>$install){
        if(!str_contains($body,"require_once __DIR__.'/$file';"))throw new RuntimeException('Connection installer does not load '.$file);
        preg_match_all('/\b('.preg_quote($install,'/').')\s*\(\s*\$pdo\s*\)\s*;/', $body, $hooks);
        if(count($hooks[1])!==1)throw new RuntimeException('Connection installer must call '.$install.' exactly once.');
        $hooks[1][0]($connection);
    }
    $GLOBALS['calls'][]=__FUNCTION__;
}
// Readiness and DDL are the production TEST MODE functions; this page fixture
// isolates the rest of the broad Phone installer, covered by its native journey.
$testDdl=file_get_contents(dirname(__DIR__).'/includes/phone-test-mode-v1.php');
$testStart=strpos($testDdl,'function vp3_phone_test_ready_v1(');$testEnd=strpos($testDdl,'function vp3_phone_test_need_v1(',$testStart);
eval(substr($testDdl,$testStart,$testEnd-$testStart));
require_once dirname(__DIR__).'/includes/phone-browser-settings-v1.php';
require_once dirname(__DIR__).'/includes/phone-call-returns-v1.php';
require_once dirname(__DIR__).'/includes/phone-call-review-v1.php';
require_once dirname(__DIR__).'/includes/agent-operator-decision-v1.php';
function upgrade_fixture_call_returns(PDO $pdo):void{
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_browser_deliveries_v1(owner_user_id INTEGER,conversation_id INTEGER,chat_agent_id INTEGER,chat_message_id INTEGER,event_key TEXT)');
    vp3_phone_return_settings_install_v1($pdo,'');
}
function vp3_phone_workspace_ensure_schema_v1(PDO $connection):void{vp3_call_review_install_v1($connection);vp3_operator_decision_install_v1($connection);vp3_phone_test_install_v1($connection);vp3_phone_browser_settings_install_v1($connection);upgrade_fixture_call_returns($connection);vp3_video_rough_cut_schema_v1($connection,'');$GLOBALS['calls'][]=__FUNCTION__;}
require_once dirname(__DIR__).'/includes/main-feed-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-schema-v1.php';
require_once dirname(__DIR__).'/includes/production-desk-schema-v1.php';
require_once dirname(__DIR__).'/includes/production-story-shots-v1.php';
require_once dirname(__DIR__).'/includes/phone-trip-guest-v1.php';
require_once dirname(__DIR__).'/includes/phone-trip-stop-v1.php';
require_once dirname(__DIR__).'/includes/phone-trip-stop-history-v1.php';
require_once dirname(__DIR__).'/includes/phone-video-scenes-v1.php';
function vp3_phone_schema_v1(PDO $connection): void
{
    $connection->exec('CREATE TABLE IF NOT EXISTS vp3_productions_v1 (id CHAR(32) PRIMARY KEY)');
    $connection->exec('CREATE TABLE IF NOT EXISTS vp3_production_stories_v1 (id CHAR(32) PRIMARY KEY)');
    vp3_story_shot_schema_v1($connection,'');
    vp3_desk_install_v1($connection,'');
    vp3_scene_schema_v1($connection,'');
    vp3_phone_trip_guest_install_v1($connection,'');
    vp3_phone_trip_stop_install_v1($connection,'');
    vp3_phone_trip_stop_history_install_v1($connection,'');
    vp3_phone_agent_workspace_install_v1($connection);
    vp3_phone_agent_workspace_worker_install_v1($connection);
    $GLOBALS['calls'][]=__FUNCTION__;
}

if($ownerPhones)$fixture->exec('INSERT INTO users(id,is_active) VALUES(1,1)');
$fixture->exec('CREATE TABLE team_user_presence(user_id INTEGER PRIMARY KEY, presence_mode TEXT, social_chat_enabled INTEGER, sound_enabled INTEGER, agent_voice_enabled INTEGER, agent_assisted_phone_chat_enabled INTEGER)');
$fixture->exec('INSERT INTO team_user_presence (user_id) VALUES (1)');
if ($mode !== 'post') {
    $fixture->exec('ALTER TABLE team_user_presence ADD COLUMN auto_greet_enabled TINYINT(1) NOT NULL DEFAULT 0');
    $fixture->exec('UPDATE team_user_presence SET auto_greet_enabled=1 WHERE user_id=1');
}
if (!in_array($mode,['post','missing-orb-shape'],true)) {
    $fixture->exec("ALTER TABLE team_user_presence ADD COLUMN agent_orb_shape VARCHAR(16) NOT NULL DEFAULT 'orbit'");
    $fixture->exec("UPDATE team_user_presence SET agent_orb_shape='particle_face' WHERE user_id=1");
}
$fixture->exec('CREATE TABLE agent_commerce_products_v800(id INTEGER PRIMARY KEY)');
$fixture->exec('CREATE TABLE agent_commerce_orders_v800(id INTEGER PRIMARY KEY)');
$fixture->exec('CREATE TABLE agent_commerce_checkout_attempts_v800(id INTEGER PRIMARY KEY)');
function agent_commerce_ensure_schema_v800(?PDO $pdo=null): void
{
    initiative_product_launch_schema_v1($pdo??$GLOBALS['fixture']);
    profile_promotion_attribution_schema_v1($pdo??$GLOBALS['fixture']);
    profile_promotion_capture_install_v1($pdo??$GLOBALS['fixture'],'checkout');
    $GLOBALS['calls'][]=__FUNCTION__;
}
// Older Profile migrations are isolated dependencies in this page fixture. Keep
// their historical attention/notification shape, then execute real PA4B DDL.
// Actual writer clock behavior is covered by profile-event-clock-v1.php. The
// page fixture isolates those writers while exercising real upgrade readiness.
const VP3_PROFILE_EVENT_CREATE_CLOCK_CONTRACT_V1='vp3.profile-event-clock.v1';
const VP3_PROFILE_CONVERSION_CLOCK_CONTRACT_V1='vp3.profile-event-clock.v1';
function profile_event_create(): never {throw new LogicException('An upgrade must not create a visitor event.');}
function profile_conversion_outcome_record_v179(): never {throw new LogicException('An upgrade must not create a conversion.');}
function profile_agent_ensure_schema(?PDO $connection=null): void
{
    $p=$connection??$GLOBALS['fixture'];
    $p->exec('CREATE TABLE IF NOT EXISTS profile_events (id INTEGER PRIMARY KEY,owner_user_id INTEGER NOT NULL)');
    $p->exec('CREATE TABLE IF NOT EXISTS profile_agent_messages (id INTEGER PRIMARY KEY)');
    vp3_profile_chat_attachment_install_v1($p);
    $p->exec("CREATE TABLE IF NOT EXISTS agent_attention_items(id INTEGER PRIMARY KEY,owner_user_id INTEGER,source_event_id INTEGER UNIQUE,source_conversation_id INTEGER,profile_agent_id INTEGER,visitor_user_id INTEGER,attention_type VARCHAR(50),priority INTEGER,status VARCHAR(20) DEFAULT 'pending',headline VARCHAR(255),summary TEXT,assessment TEXT,recommended_response TEXT,actions_json TEXT,context_json TEXT,snoozed_until DATETIME,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $p->exec("CREATE TABLE IF NOT EXISTS notifications(id INTEGER PRIMARY KEY,user_id INTEGER,type VARCHAR(80),title VARCHAR(255),body TEXT,target_url TEXT,source_type VARCHAR(80),source_id INTEGER,is_read INTEGER DEFAULT 0,read_at DATETIME,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
}
// Load only the production DDL functions; unrelated upgrade dependencies stay isolated.
foreach([['agent-task-lists-v1.php','vp3_task_lists_schema_v1','vp3_task_lists_ready_v1'],['participant-updates-v1.php','vp3_participant_updates_schema_v1','vp3_participant_updates_ready_v1']] as [$file,$schema,$ready]){
    $ddl=file_get_contents(dirname(__DIR__).'/includes/'.$file);$start=strpos($ddl,'function '.$schema.'(');$end=strpos($ddl,'function '.$ready.'(',$start);eval(substr($ddl,$start,$end-$start));
}
$checkoutDdl=file_get_contents(dirname(__DIR__).'/includes/profile-conversation-checkout-pa5.php');
$checkoutStart=strpos($checkoutDdl,'function '.'vp3_profile_checkout_ensure_schema_pa5(');
$checkoutEnd=strpos($checkoutDdl,'function '.'vp3_profile_checkout_require_pa5(',$checkoutStart);
eval(substr($checkoutDdl,$checkoutStart,$checkoutEnd-$checkoutStart));
if($mode!=='post')vp3_profile_checkout_ensure_schema_pa5($fixture);

$missingYouTube=str_starts_with($mode,'missing-vp3_youtube_')||$mode==='missing-vp3_initiative_youtube_playlist_v1';
$missingHardware=str_starts_with($mode,'missing-vp3_hardware_')||str_starts_with($mode,'missing-vp3_store_');
$missingHardware=$missingHardware||in_array($mode,array_map(fn($table)=>'missing-'.$table,$deviceTables),true);
$missingGithubCalls=in_array($mode,array_map(fn($table)=>'missing-'.$table,$githubCallTables),true);
$missingGithubChat=in_array($mode,array_map(fn($table)=>'missing-'.$table,$githubChatTables),true);
$missingGithubCi=in_array($mode,array_map(fn($table)=>'missing-'.$table,$githubCiTables),true);
$missingDeskTasks=in_array($mode,['missing-vp3_desk_tasks_v1','missing-vp3_desk_task_history_v1','missing-vp3_desk_video_deliveries_v1','missing-vp3_desk_video_reviews_v1','missing-vp3_desk_video_revision_tasks_v1','missing-vp3_desk_video_revision_signals_v1','missing-vp3_desk_video_review_work_v1','missing-vp3_desk_video_review_signals_v1'],true);
$missingRoughCut=in_array($mode,['missing-vp3_video_rough_cut_saves_v1','missing-vp3_video_exports_v1','missing-vp3_video_export_chat_v1'],true);
$missingTrip=in_array($mode,array_map(fn($table)=>'missing-'.$table,$tripTables),true);
$missingShotList=in_array($mode,array_map(fn($table)=>'missing-'.$table,$shotTables),true);
$missingEventTable=str_starts_with($mode,'missing-')&&in_array(substr($mode,8),$eventTables,true);
$missingReview=in_array($mode,array_map(fn($table)=>'missing-'.$table,$reviewTables),true);
$missingTable=$missingReview||$missingEventTable||in_array($mode,['missing-vp3_companion_queue_views','missing-vp3_card_scan_emails','missing-vp3_contact_followup_drafts','missing-vp3_card_events','missing-vp3_event_card_scans','missing-vp3_contact_meeting_notes','missing-vp3_contact_card_backs','missing-vp3_companion_players','missing-vp3_contact_cards'],true)||(str_starts_with($mode,'missing-')&&in_array(substr($mode,8),$sharedListTables,true))||$missingShotList||$missingTrip||$missingRoughCut||$missingDeskTasks||$missingGithubCi||in_array($mode,['missing-phone_browser_account_settings_v1','missing-phone_return_schedules_v1','missing-phone_callback_reminder_receipts_v1','missing-phone_callback_dismissals_v1','missing-phone_caller_name_settings_v1'],true)||str_starts_with($mode,'missing-vp3_phone_test_')||str_starts_with($mode,'missing-agent_')||str_starts_with($mode,'missing-profile_')||$missingYouTube||$missingHardware||$missingGithubCalls||$missingGithubChat||str_starts_with($mode,'missing-vp3_canvas_image_chat_')||str_starts_with($mode,'missing-vp3_call_')||$mode==='missing-vp3_profile_canvases_v1'||str_starts_with($mode,'missing-vp3_coding_canvas_image_');
$modern=$provider||in_array($mode,['already-ready','lists-only','participants-only','complete-get','missing-orb-shape','missing-ai-service-usage','missing-coding-canvas','missing-replacement-pending-index','missing-operator-dispatch-index','missing-scene-due-index','missing-canvas-source-index'],true)||$missingTable||isset($partialSpeech[$mode])||$phoneContacts||$operatorPolicies||$ownerPhones||$music;
$fixture->exec('CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY)');
if($modern&&$mode!=='missing-ai-service-usage')$fixture->exec('ALTER TABLE ai_execution_ledger ADD COLUMN service_attempt_key TEXT');
function vp3_ai_service_usage_ready_v1(PDO $pdo): bool
{
    try{return $pdo->query('SELECT service_attempt_key FROM ai_execution_ledger WHERE 1=0')!==false;}
    catch(PDOException){return false;}
}
function ai_usage_accounting_v032_ensure_schema(?PDO $pdo=null): void
{
    $pdo??=$GLOBALS['fixture'];
    if(!vp3_ai_service_usage_ready_v1($pdo))$pdo->exec('ALTER TABLE ai_execution_ledger ADD COLUMN service_attempt_key TEXT');
    $GLOBALS['calls'][]=__FUNCTION__;
}
if($modern && !in_array($mode,['owner-phone-old-get','owner-phone-old-post'],true)){
    VP3OperatorOwnerPhoneV1::install($fixture);
    if($mode==='owner-phone-preserve-post')$fixture->exec("INSERT INTO phone_operator_owner_preferences_v1(owner_user_id,phone_e164,phone_revision,revision,updated_epoch) VALUES(1,'+16025550100',3,4,1800000000)");
}
if($modern){vp3_task_phone_shares_schema_v3($fixture);vp3_video_export_install_v1($fixture);vp3_video_rough_cut_schema_v1($fixture,'');vp3_task_ft_schema_v4($fixture);vp3_phone_test_install_v1($fixture);vp3_motion_training_schema_v1($fixture);tv_schema_v1($fixture);reminder_schema_v1($fixture);if($mode!=='participants-only'){vp3_task_lists_schema_v1($fixture);vp3_task_place_list_schema_v1($fixture);}if($mode!=='lists-only')vp3_participant_updates_schema_v1($fixture);vp3_profile_handoff_ensure_schema_pa3($fixture);vp3_profile_call_ensure_schema_pa3c($fixture);vp3_profile_call_activity_ensure_schema_pa3c($fixture);vp3_profile_speech_ensure_schema_pa4a($fixture);profile_agent_ensure_schema($fixture);vp3_profile_attention_ensure_schema_pa4b($fixture);vp3_profile_projection_ensure_schema_pa4b($fixture);vp3_profile_event_clock_install_v1($fixture);}
if($modern){
    vp3_profile_visit_music_install_v1($fixture);
    vp3_phone_schema_v1($fixture);
    vp3_main_feed_install_v1($fixture);
    vp3_call_review_install_v1($fixture);
    vp3_operator_decision_install_v1($fixture);
    vp3_github_escalations_install_v1($fixture);
    vp3_chat_github_watches_install_v1($fixture);
    vp3_github_ci_install_v1($fixture);
    vp3_github_releases_install_v1($fixture);
    vp3_github_linked_install_v1($fixture);
    foreach($musicModules as [, $install])$install($fixture);
    vp3_phone_browser_settings_install_v1($fixture);upgrade_fixture_call_returns($fixture);
    vp3_profile_responses_install_v1($fixture);
    vp3_profile_browser_voice_install_v1($fixture);
    vp3_profile_visitor_replies_install_v1($fixture);
    vp3_profile_visitor_replies_crm_install_v1($fixture);
    vp3_profile_reply_followthrough_install_v1($fixture);
    $fixture->exec("INSERT INTO profile_agent_response_settings_v1(owner_user_id,mode,revision,created_at_ms,updated_at_ms) VALUES(1,'user_responses',4,1800000000000,1800000001000)");
    $fixture->exec('UPDATE profile_agent_response_settings_v1 SET target_seconds=3600 WHERE owner_user_id=1');
    if ($mode !== 'missing-coding-canvas') vp3_coding_canvas_schema_v1($fixture);
    vp3_profile_canvases_install_v1($fixture);
    vp3_hardware_builds_install_v1($fixture);
    vp3_hardware_store_install_v1($fixture);
    vp3_hardware_store_payment_install_v1($fixture);
    vp3_hardware_owned_install_v1($fixture);
    vp3_device_install_v1($fixture);
    $fixture->exec("INSERT INTO vp3_profile_canvases_v1(canvas_id,owner_user_id,listed,generation) VALUES('00000000-0000-4000-8000-000000000001',1,1,3)");
    initiative_product_launch_schema_v1($fixture);
    profile_promotion_attribution_schema_v1($fixture);
    profile_promotion_capture_install_v1($fixture,'checkout');
    agent_connection_youtube_consent_schema_v1($fixture);
    agent_connection_youtube_quota_schema_v1($fixture);
    agent_connection_youtube_results_schema_v1($fixture);
    vp3_youtube_playback_install_v1($fixture);
    vp3_youtube_picks_install_v1($fixture);
}
if($music){
    $fixture->exec('INSERT INTO users(id,is_active) VALUES(1,1)');
    // Retain a row in every installed private table through the real upgrade.
    // The page must not rewrite saved choices, evidence or request receipts.
    foreach($musicTables as $table=>$column){
        $values=[];
        foreach($fixture->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC) as $field){
            if($field['name']==='sequence_id')continue;
            $values[$field['name']]=preg_match('/INT/i',$field['type'])?1:'preserved-'.$field['name'];
        }
        $q=$fixture->prepare('INSERT INTO '.$table.'('.implode(',',array_keys($values)).') VALUES('.implode(',',array_fill(0,count($values),'?')).')');$q->execute(array_values($values));
    }
    if(isset($musicFaultModes[$mode])){
        [$table,$column,$fault]=$musicFaultModes[$mode];
        if(str_starts_with($fault,'missing-'))$fixture->exec('DROP TABLE '.$table);
        else $fixture->exec('ALTER TABLE '.$table.' RENAME COLUMN '.$column.' TO removed_'.$column);
    }
}
require_once dirname(__DIR__).'/includes/companion-tools-schema.php';
require_once dirname(__DIR__).'/includes/specialist-events-v1.php';
if($modern){
    vp3_companion_tools_schema($fixture);
    vp3_specialist_events_install_v1($fixture);
}
if($missingTable){$missing=substr($mode,8);if(!in_array($missing,$newTables,true))throw new RuntimeException('Invalid missing table fixture.');$fixture->exec('DROP TABLE '.$missing);}
if(isset($partialSpeech[$mode])){[$table,$column]=$partialSpeech[$mode];$fixture->exec('ALTER TABLE '.$table.' RENAME COLUMN '.$column.' TO removed_'.$column);unset(schema_metadata_state($fixture)->columns[$table][$column]);}
// This page fixture isolates the broad Phone installers. Represent their indexed
// columns in SQLite so the real metadata checks can distinguish an old database.
foreach([
    ['phone_operator_scheduled_assignments_v1','idx_operator_due_v1',['enabled','next_due_epoch','owner_user_id','event_id']],
    ['phone_operator_occurrences_v1','idx_operator_dispatch_v1',['state','start_epoch','owner_user_id','event_id','end_epoch']],
    ['phone_recording_jobs_v1','idx_phone_recording_call_jobs_v1',['owner_user_id','origin_kind','call_id','id']],
] as [$table,$index,$columns]){
    if($operatorPolicies&&$table!=='phone_recording_jobs_v1')continue; // This mode runs the real Operator installer.
    $fixture->exec('CREATE TABLE IF NOT EXISTS '.$table.' ('.implode(',',$columns).')');
    schema_metadata_ensure_index($fixture,$table,$index,$columns);
}
if($mode==='missing-replacement-pending-index')$fixture->exec('DROP INDEX idx_agent_task_replacements_v1_pending');
if($mode==='missing-operator-dispatch-index')$fixture->exec('DROP INDEX idx_operator_dispatch_v1');
if($mode==='missing-scene-due-index')$fixture->exec('DROP INDEX vp3_scene_due');
if($mode==='missing-canvas-source-index')$fixture->exec('DROP INDEX vp3_canvas_edit_request_v1');
if (in_array($mode,['already-ready','tv-only'],true)) tv_schema_v1($fixture);
if ($mode === 'already-ready') reminder_schema_v1($fixture);
if ($mode === 'state-only') $fixture->exec('CREATE TABLE tv_watching_state_v1 (owner_user_id BIGINT PRIMARY KEY)');
if ($mode === 'records-only') $fixture->exec('CREATE TABLE tv_watching_records_v1 (owner_user_id BIGINT)');
// Seeding and fault injection represent the previously installed database.
// The upgrade request starts with a fresh positive metadata cache.
$metadata=schema_metadata_state($fixture);$metadata->tables=[];$metadata->columns=[];
$calls = []; $dbCalls = 0; $flashes = []; $redirects = [];
function db(): ?PDO { $GLOBALS['dbCalls']++; return $GLOBALS['mode'] === 'missing-db' ? null : $GLOBALS['fixture']; }
function setting(...$args): string { return '1'; }
function table_exists(string $name): bool {
    if ($name==='music_hosting_batches_v1') return schema_metadata_table_exists($GLOBALS['fixture'],$name);
    if (!in_array($name, array_merge(['tv_watching_state_v1', 'tv_watching_records_v1','agent_reminders_v1','agent_reminder_occurrences_v1','agent_reminder_context_v1','agent_reminder_turns_v1'],$GLOBALS['newTables']), true)) return true;
    $q = $GLOBALS['fixture']->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
    $q->execute([$name]); return (bool)$q->fetchColumn();
}
function verify_csrf(): bool { return $GLOBALS['mode'] !== 'csrf'; }
function require_permission(string $permission): void { if ($permission !== 'users.manage') throw new RuntimeException('Upgrade permission changed'); }
function flash(...$args): void { $GLOBALS['flashes'][] = $args; }
function redirect(string $url): void { $GLOBALS['redirects'][] = $url; }
function url(string $path): string { return $path; }
function e(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function csrf_field(): string { return ''; }
function migration_dependency(string $name, array $args): bool {
    if (str_contains($name, 'schema_ready') || str_ends_with($name, '_ready') || $name === 'column_exists' || $name === 'personal_capability_seeded_v242') return true;
    if (str_contains($name, 'schema') || str_contains($name, 'seed') || str_contains($name, 'migrate') || $name === 'ai_haiku55_upgrade_defaults') $GLOBALS['calls'][] = $name;
    return true;
}

// Keep legacy catalog metadata isolated, but use the actual provider
// installers and column readers. Generic boolean stubs cannot inspect DDL.
require_once dirname(__DIR__).'/includes/music-provider-v1.php';
function music_song_metadata_v1_uuid(): string { return 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'; }
$fixture->exec('CREATE TABLE artist_catalog_albums_v181 (id INTEGER PRIMARY KEY)');
$source = file_get_contents(getenv('VP3_UPGRADE_SOURCE') ?: dirname(__DIR__).'/upgrade.php');
// Replace includes only; keep the real permission, CSRF, migration order, error handling and rendering.
$source = preg_replace('/^\s*require(?:_once)?\s+[^;]+;\R/m', "\n", $source);
$tokens = token_get_all($source); $functions = [];
foreach ($tokens as $i => $token) {
    if (!is_array($token) || $token[0] !== T_STRING) continue;
    $next = $i + 1; while (isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) $next++;
    $previous = $i - 1; while ($previous >= 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_WHITESPACE) $previous--;
    if (($tokens[$next] ?? null) !== '(' || (is_array($tokens[$previous] ?? null) && in_array($tokens[$previous][0], [T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true))) continue;
    $name = $token[1];
    if ($name === 'vp3_upgrade_complete' || function_exists($name) || class_exists($name)) continue;
    $functions[$name] = in_array($name, ['knowledge_r6_ensure_schema', 'knowledge_r7_ensure_schema', 'knowledge_r8_ensure_schema', 'workspace_native_schema_v1',
        'vp3_specialist_install_complete_v1','vp3_specialist_management_ensure_schema_v1','vp3_specialist_management_migrate_existing_accounts_v1'], true);
}
foreach ($functions as $name => $typed) {
    // The metadata installer returns a report, not the generic success boolean.
    if ($name === 'music_song_metadata_v1_install') eval('function '.$name.'(PDO $connection): array { if ($connection !== $GLOBALS["fixture"]) throw new RuntimeException("Wrong upgrade connection"); $GLOBALS["calls"][]=__FUNCTION__; return ["schema_ready"=>true,"checked"=>0,"migrated"=>0,"already_migrated"=>0,"staged"=>0,"issues"=>[],"open_issues"=>0]; }');
    elseif ($typed) eval('function '.$name.'(PDO $connection, ...$args) { if ($connection !== $GLOBALS["fixture"]) throw new RuntimeException("Wrong upgrade connection"); return migration_dependency(__FUNCTION__, [$connection, ...$args]); }');
    else eval('function '.$name.'(...$args) { return migration_dependency(__FUNCTION__, $args); }');
}

$_SERVER['REQUEST_METHOD'] = (in_array($mode, ['get', 'state-only', 'records-only', 'tv-only','lists-only','participants-only','complete-get','missing-orb-shape','missing-ai-service-usage','missing-coding-canvas','missing-replacement-pending-index','missing-operator-dispatch-index','missing-scene-due-index','missing-canvas-source-index','phone-contacts-old-get','phone-contacts-ready-get','operator-policy-old-get','operator-policy-ready-get','owner-phone-old-get','owner-phone-ready-get'], true)||$missingTable||isset($partialSpeech[$mode])) ? 'GET' : 'POST';
if($modern)music_provider_v1_install($fixture);
if($provider){
    $providerBefore=music_provider_v1_installation($fixture);
    $fixture->exec($providerModes[$mode]);
}
if($music||$provider)$_SERVER['REQUEST_METHOD']=str_ends_with($mode,'-get')?'GET':'POST';
// Reproduce the reported deployment: bootstrap does not supply a page-local PDO.
$pdo = null;
$phoneContactSchemaBefore=$phoneContacts?$fixture->query('SELECT type,name,sql FROM sqlite_master ORDER BY type,name')->fetchAll(PDO::FETCH_ASSOC):[];
$phoneContactChangesBefore=$phoneContacts?(int)$fixture->query('SELECT total_changes()')->fetchColumn():0;
$musicSchemaBefore=$music?$fixture->query('SELECT type,name,sql FROM sqlite_master ORDER BY type,name')->fetchAll(PDO::FETCH_ASSOC):[];
$musicChangesBefore=$music?(int)$fixture->query('SELECT total_changes()')->fetchColumn():0;
$musicRowsBefore=[];
if($music)foreach($musicTables as $table=>$column){
    try{$musicRowsBefore[$table]=$fixture->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);}catch(PDOException){}
}
$schemaVersionBefore=(int)$fixture->query('PRAGMA schema_version')->fetchColumn();
$changesBefore=(int)$fixture->query('SELECT total_changes()')->fetchColumn();
ob_start(); eval(preg_replace('/^<\?php\s*/', '', $source)); $html = ob_get_clean();
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
if($provider)check($providerBefore===music_provider_v1_installation($fixture),'Upgrade changed the provider installation');
if($mode==='complete-get'||isset($partialSpeech[$mode])||($provider&&$_SERVER['REQUEST_METHOD']==='GET')){
    check((int)$fixture->query('PRAGMA schema_version')->fetchColumn()===$schemaVersionBefore
        &&(int)$fixture->query('SELECT total_changes()')->fetchColumn()===$changesBefore,
        'Schema readiness GET must not change any database structure or records');
}
if($music){
    $ready=$mode==='music-ready-get'||$_SERVER['REQUEST_METHOD']==='POST';
    check($complete===$ready,'Music schema readiness did not match actual installed storage: '.$mode);
    check(str_contains($html,'Run Upgrade')!==$ready,'Music upgrade control was hidden for missing required storage');
    foreach($musicRowsBefore as $table=>$rows)check($fixture->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC)===$rows,'Upgrade rewrote private music rows in '.$table);
    if($_SERVER['REQUEST_METHOD']==='GET'){
        check($dbCalls===1&&$calls===[],'Music upgrade GET must be read-only and reuse its connection');
        check($musicSchemaBefore===$fixture->query('SELECT type,name,sql FROM sqlite_master ORDER BY type,name')->fetchAll(PDO::FETCH_ASSOC),'Music upgrade GET changed schema');
        check($musicChangesBefore===(int)$fixture->query('SELECT total_changes()')->fetchColumn(),'Music upgrade GET wrote data');
        check(!str_contains($html,'installed and ready')||$ready,'Incomplete music schema was reported ready');
    }else{
        check($error===''&&$dbCalls===2&&$pdo===$fixture,'Music upgrade POST did not use the shared connection: '.$error);
        foreach($musicModules as [,,, $readiness])check($readiness($fixture),'Upgrade skipped real music schema '.$readiness);
        check(count($flashes)===1&&$redirects===['/admin/users.php'],'Music upgrade did not finish normally');
        if(isset($musicFaultModes[$mode]))check((int)$fixture->query('SELECT COUNT(*) FROM '.$musicFaultModes[$mode][0])->fetchColumn()===0,'Upgrade fabricated private music history');
    }
} elseif($ownerPhones){
    $ready=$mode!=='owner-phone-old-get';
    check($complete===$ready&&VP3OperatorOwnerPhoneV1::ready($fixture)===$ready,'Owner phone upgrade readiness did not match actual schema');
    if($_SERVER['REQUEST_METHOD']==='GET')check($dbCalls===1&&$calls===[],'Owner phone GET must remain read-only');
    else check($error===''&&$dbCalls===2&&$pdo===$fixture,'Owner phone upgrade POST did not use shared connection: '.$error);
    if($ready){
        $rows=$fixture->query('SELECT * FROM phone_operator_owner_preferences_v1')->fetchAll(PDO::FETCH_ASSOC);
        if($mode==='owner-phone-preserve-post'){
            check(count($rows)===1&&(int)$rows[0]['revision']===4&&(int)$rows[0]['phone_revision']===3&&$rows[0]['phone_e164']==='+16025550100','Upgrade modified existing private phone');
            check((int)$rows[0]['updates_requested']===0&&(int)$rows[0]['hello_requested']===0,'Upgrade opted in existing user');
        }else check($rows===[],'Upgrade must not create owner preferences');
    }
} elseif($operatorPolicies){
    $ready=$mode!=='operator-policy-old-get';
    check($complete===$ready&&vp3_operator_auto_call_schema_ready_v1($fixture)===$ready,'Operator migration readiness did not match actual installed storage');
    check($fixture->query('SELECT value FROM existing_content')->fetchColumn()==='preserve me','Operator upgrade must preserve existing content');
    if($_SERVER['REQUEST_METHOD']==='GET')check($dbCalls===1&&$calls===[],'Operator GET must not install missing preferences');
    else check($error===''&&$dbCalls===2&&$pdo===$fixture,'Operator upgrade POST must install using the real shared connection');
    if($ready)check((int)$fixture->query('SELECT COUNT(*) FROM phone_operator_contact_policies_v1')->fetchColumn()===0,'Upgrade cannot authorize any contact');
} elseif($phoneContacts){
    if($_SERVER['REQUEST_METHOD']==='GET'){
        $ready=$mode==='phone-contacts-ready-get';
        check($complete===$ready&&$dbCalls===1&&$calls===[],'Phone contact GET must reuse lazy PDO and inspect actual readiness without migrations');
        check(vp3_phone_caller_contacts_schema_ready_v1($fixture)===$ready,'Phone contact page readiness did not match actual nullable email storage');
        check($phoneContactSchemaBefore===$fixture->query('SELECT type,name,sql FROM sqlite_master ORDER BY type,name')->fetchAll(PDO::FETCH_ASSOC),'Phone contact GET changed the installed schema');
        check($phoneContactChangesBefore===(int)$fixture->query('SELECT total_changes()')->fetchColumn(),'Phone contact GET wrote source data');
        check(str_contains($html,'Run Upgrade')!==$ready,'Phone contact GET displayed the wrong upgrade control');
        check(!$ready||str_contains($html,'installed and ready'),'Nullable phone contact CRM should report installed and ready');
        check($fixture->query('SELECT email_normalized FROM crm_contacts WHERE id=1')->fetchColumn()===($ready?null:''),'Phone contact GET altered the existing email identity');
    }else{
        check($error===''&&$complete,'Phone contact upgrade POST did not finish: '.$error);
        check($dbCalls===2&&$pdo===$fixture,'Phone contact POST did not acquire then reuse the upgrade connection');
        check(vp3_phone_caller_contacts_schema_ready_v1($fixture),'Phone contact POST skipped actual nullable email migration');
        check($fixture->query('SELECT email_normalized FROM crm_contacts WHERE id=1')->fetchColumn()===null,'Phone contact POST did not clear legacy blank email identity');
        check($fixture->query('SELECT name FROM crm_contacts WHERE id=1')->fetchColumn()==='Existing phone contact','Phone contact POST changed the source contact');
        $core=array_search('crm_v180_ensure_schema',$calls,true);$platform=array_search('campaigns_rewards_platform_ensure_schema_v100',$calls,true);
        check($core!==false&&$platform!==false&&$core<$platform,'Phone contact POST must install CRM before platform owner storage');
        check(count($flashes)===1&&$redirects===['/admin/users.php'],'Phone contact upgrade did not finish normally');
    }
} elseif ($provider && $_SERVER['REQUEST_METHOD']==='GET') {
    check(!$complete&&$dbCalls===1&&$calls===[]&&str_contains($html,'Run Upgrade'),'Provider gap did not request a read-only upgrade: '.$mode);
} elseif ($provider || in_array($mode, ['post', 'already-ready'], true)) {
    check($error === '', 'Upgrade POST failed: '.$error);
    check($dbCalls === ($mode==='post'?1:2) && $pdo === $fixture, 'Upgrade must acquire its connection before the first migration and reuse it for final readiness');
    $full=!in_array($mode,['already-ready','provider-reporting-post'],true);
    if(!$full)check(!$calls&&(int)$fixture->query('SELECT total_changes()')->fetchColumn()===$changesBefore,
        'Current and reporting-only upgrades must avoid owner backfills');
    if($mode==='already-ready')check((int)$fixture->query('PRAGMA schema_version')->fetchColumn()===$schemaVersionBefore,
        'Retrying an up-to-date upgrade ran DDL');
    if($full)foreach (['social_feed_schema_v1', 'knowledge_r6_ensure_schema', 'knowledge_r7_ensure_schema', 'knowledge_r8_ensure_schema', 'workspace_native_schema_v1', 'artist_music_v185_ensure_schema'] as $name) check(in_array($name, $calls, true), 'Upgrade did not reach '.$name);
    check(table_exists('tv_watching_state_v1') && table_exists('tv_watching_records_v1') && reminder_ready_v1($fixture) && $complete, 'Upgrade skipped TV/reminder storage');
    foreach($newTables as $table)check(table_exists($table),'Upgrade skipped required table '.$table);
    foreach($shotTables as $table)check((int)$fixture->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'Upgrade must not create shot plans or requests');
    check((int)$fixture->query('SELECT COUNT(*) FROM vp3_video_rough_cut_saves_v1')->fetchColumn()===0,'Upgrade must not create video drafts or save receipts');
    check((int)$fixture->query('SELECT COUNT(*) FROM vp3_video_exports_v1')->fetchColumn()===0,'Upgrade must not queue video exports');
    check((int)$fixture->query('SELECT COUNT(*) FROM vp3_video_export_chat_v1')->fetchColumn()===0,'Upgrade must not post any export receipts to Chat');
    check((int)$fixture->query('SELECT COUNT(*) FROM vp3_desk_video_deliveries_v1')->fetchColumn()===0
        && (int)$fixture->query('SELECT COUNT(*) FROM vp3_desk_video_reviews_v1')->fetchColumn()===0,
        'Upgrade must not share or review any exported video');
    check(vp3_desk_video_revisions_ready_v1($fixture)
        && (int)$fixture->query('SELECT COUNT(*) FROM vp3_desk_video_revision_tasks_v1')->fetchColumn()===0
        && (int)$fixture->query('SELECT COUNT(*) FROM vp3_desk_video_revision_signals_v1')->fetchColumn()===0
        && (int)$fixture->query('SELECT COUNT(*) FROM vp3_desk_video_review_work_v1')->fetchColumn()===0
        && (int)$fixture->query('SELECT COUNT(*) FROM vp3_desk_video_review_signals_v1')->fetchColumn()===0,
        'Upgrade must not assign video revisions or create Chat notifications');
    foreach($sharedListTables as $table)check((int)$fixture->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'Upgrade must not create phone grants, assignments, alerts, reminders or activity in '.$table);
    check(vp3_github_escalations_ready_v1($fixture),'Upgrade skipped real GitHub escalation storage');
    check(vp3_chat_github_watches_ready_v1($fixture),'Upgrade skipped real GitHub Chat watch storage');
    check(vp3_github_linked_ready_v1($fixture),'Upgrade skipped coordinated release storage');
    check((int)$fixture->query('SELECT COUNT(*) FROM agent_github_linked_plans_v1')->fetchColumn()===0&&(int)$fixture->query('SELECT COUNT(*) FROM homeserver_linked_release_evidence_v1')->fetchColumn()===0,'Upgrade must not create linked plans or native publication evidence');
    check(vp3_github_releases_ready_v1($fixture),'Upgrade skipped real private GitHub release storage');
    check((int)$fixture->query('SELECT COUNT(*) FROM agent_github_releases_v1')->fetchColumn()===0,'Upgrade must not create release reviews or trigger provider work');
    check(vp3_github_ci_ready_v1($fixture),'Upgrade skipped real GitHub CI snapshot storage');
    check((int)$fixture->query('SELECT COUNT(*) FROM agent_github_ci_insights_v1')->fetchColumn()===0,'Upgrade must not create CI snapshots or start collectors');
    check(count(array_filter($calls,fn($call)=>$call==='agent_connections_install_v1'))===($full?1:0),'Only a full upgrade may run the canonical connection installer, exactly once');
    foreach($githubCallTables as $table)check((int)$fixture->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'Upgrade must not create GitHub call consent, incidents or call requests in '.$table);
    foreach($githubChatTables as $table)check((int)$fixture->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'Upgrade must not create GitHub Chat requests, watches, cards or deliveries in '.$table);
    check(vp3_profile_responses_ready_v1($fixture),'Upgrade skipped Profile response settings or owner requests');
    check(vp3_profile_browser_voice_ready_v1($fixture),'Upgrade skipped Profile voice turns or verified call event storage');
    check(vp3_profile_response_followthrough_ready_v1($fixture),'Upgrade skipped Profile targets or exact reminder revisions');
    check(vp3_profile_visitor_replies_ready_v1($fixture)&&vp3_profile_visitor_replies_crm_ready_v1($fixture),'Upgrade skipped visitor reply evidence, consent or verified CRM association storage');
    check(vp3_profile_reply_followthrough_ready_v1($fixture),'Upgrade skipped exact reply review state or idempotent action receipts');
    foreach(['profile_reply_followthrough_v1','profile_reply_followthrough_operations_v1','profile_visitor_reply_subscriptions_v1','profile_visitor_reply_events_v1','profile_visitor_reply_tokens_v1','profile_visitor_reply_grants_v1','profile_visitor_reply_operations_v1','profile_visitor_reply_crm_links_v1'] as $table)
        check((int)$fixture->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'Upgrade must not invent visitor notification, contact or return authority in '.$table);
    check(vp3_profile_response_target_settings_v1($fixture,1)['target_seconds']===($mode==='post'?0:3600),'Upgrade changed a saved target or enabled a default target');
    check((int)$fixture->query('SELECT COUNT(*) FROM profile_browser_voice_turns_v1')->fetchColumn()===0
        &&(int)$fixture->query('SELECT COUNT(*) FROM profile_browser_phone_events_v1')->fetchColumn()===0,'Upgrade must not invent historical voice turns or carrier outcome evidence');
    $responsePolicy=vp3_profile_response_settings_v1($fixture,1);
    check($responsePolicy['mode']===($mode==='post'?'automated':'user_responses')&&$responsePolicy['revision']===($mode==='post'?0:4),'Upgrade changed the default or saved Profile response policy');
    check((int)$fixture->query('SELECT COUNT(*) FROM profile_agent_owner_requests_v1')->fetchColumn()===0,'Upgrade must not submit owner requests');
    check(chat_settings_agent_orb_shape_schema_ready_v237($fixture), 'Upgrade skipped the Agent shape preference');
    check(chat_settings_agent_orb_shape_v237($fixture, 1) === ($mode === 'post' ? 'orbit' : 'particle_face'), 'Upgrade did not preserve the default or saved Agent shape');
    check(chat_settings_agent_auto_greet_schema_ready_v237($fixture), 'Upgrade skipped Auto Greet storage');
    check(chat_settings_get_v237($fixture,1)['auto_greet_enabled'] === ($mode !== 'post'), 'Upgrade did not preserve the default or saved Auto Greet preference');
    check(vp3_youtube_playback_ready_v1($fixture), 'Upgrade skipped the YouTube playback history schema');
    check(vp3_youtube_watch_ready_v1($fixture), 'Upgrade skipped the YouTube watch time schema');
    check(vp3_youtube_playhead_ready_v1($fixture) && vp3_youtube_playlists_ready_v1($fixture), 'Upgrade skipped the YouTube resume or playlist schema');
    check(vp3_initiative_youtube_playlist_ready_v1($fixture), 'Upgrade skipped the pending YouTube report cache');
    check(vp3_ai_service_usage_ready_v1($fixture) && in_array('ai_usage_accounting_v032_ensure_schema',$calls,true)===$full, 'Upgrade skipped AI service usage storage');
    check(vp3_coding_canvas_ready_v1($fixture), 'Upgrade skipped private Coding Canvas storage');
    check(VP3OperatorOwnerPhoneV1::ready($fixture),'Upgrade skipped private owner phone storage');
    check(vp3_phone_trip_guest_ready_v1($fixture)&&vp3_phone_trip_stop_history_ready_v1($fixture)
        &&schema_metadata_column_exists($fixture,'vp3_phone_trip_stops_v1','queue_json'),'Upgrade skipped trip links or itinerary storage');
    check(vp3_profile_canvases_ready_v1($fixture), 'Upgrade skipped public Profile Canvas listing storage');
    check(vp3_hardware_builds_ready_v1($fixture), 'Upgrade skipped Hardware Builds storage');
    check(vp3_hardware_store_ready_v1($fixture) && vp3_hardware_store_payment_ready_schema_v1($fixture), 'Upgrade skipped Hardware Store ordering and payment storage');
    check(vp3_hardware_owned_ready_v1($fixture), 'Upgrade skipped purchased hardware and installation storage');
    $hardwareSeed=json_decode(file_get_contents(dirname(__DIR__).'/tools/research/hardware-store/catalog-v1.json'),true,32,JSON_THROW_ON_ERROR);
    $hardwareSeedCount=count($hardwareSeed['components'])+count($hardwareSeed['kits']);
    check((int)$fixture->query("SELECT COUNT(*) FROM vp3_hardware_store_products_v1 WHERE status='draft' AND price_cents IS NULL AND stock_on_hand IS NULL AND ready=0")->fetchColumn()===$hardwareSeedCount, 'Upgrade must seed only unpriced, unstocked, unapproved hardware drafts');
    check((int)$fixture->query("SELECT COUNT(*) FROM vp3_hardware_store_products_v1 WHERE kind='kit'")->fetchColumn()===count($hardwareSeed['kits']), 'Upgrade must retain the canonical starter kit identities');
    foreach($fixture->query('SELECT * FROM vp3_hardware_store_products_v1')->fetchAll(PDO::FETCH_ASSOC) as $hardwareProduct){
        check(vp3_hardware_store_details_view_v2($hardwareProduct,true)['manufacturer']!=='','Upgrade must seed researched technical metadata');
        if($hardwareProduct['kind']==='kit')check(count(vp3_hardware_store_kit_items_v2($hardwareProduct))>0,'Upgrade must seed canonical component references');
    }
    check((int)$fixture->query('SELECT COUNT(*) FROM vp3_hardware_store_orders_v1')->fetchColumn()===0, 'Upgrade must not create an order');
    foreach (['vp3_hardware_builds_v1','vp3_hardware_sdk_events_v1','vp3_hardware_owned_orders_v1','vp3_hardware_owned_units_v1','vp3_hardware_owned_events_v1'] as $table)
        check((int)$fixture->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0, 'Upgrade invented a hardware build or SDK report');
    check((int)$fixture->query('SELECT COUNT(*) FROM vp3_profile_canvases_v1')->fetchColumn() === ($mode === 'post' ? 0 : 1), 'Upgrade opted an app in or discarded a saved Profile Canvas choice');
    if ($mode !== 'post') check((int)$fixture->query('SELECT generation FROM vp3_profile_canvases_v1')->fetchColumn() === 3, 'Upgrade changed a saved Profile Canvas revision');
    check(vp3_profile_event_clock_ready_v1($fixture), 'Upgrade skipped forward Profile event time activation');
    check(profile_promotion_capture_ready_v1($fixture), 'Upgrade skipped immutable promotion and checkout-open evidence');
    check(count($flashes) === 1 && $redirects === ['/admin/users.php'], 'Successful upgrade did not finish normally');
} elseif ($mode === 'complete-get') {
    check($complete&&$dbCalls===1&&$calls===[],'Complete GET must inspect speech columns read-only and report ready');
    check(!str_contains($html,'Run Upgrade')&&str_contains($html,'installed and ready'),'Complete schema must not prompt another upgrade');
} elseif ($mode === 'missing-orb-shape') {
    check(!$complete && $dbCalls===1 && $calls===[], 'Missing Agent shape preference must leave the upgrade available without writing on GET');
    check(!chat_settings_agent_orb_shape_schema_ready_v237($fixture) && str_contains($html,'Run Upgrade'), 'Missing Agent shape column was added or upgrade control was hidden on GET');
} elseif ($mode === 'missing-db') {
    check($error === 'Database connection is unavailable.' && $calls === [], 'Unavailable database must stop before all migrations');
    check(str_contains($html, $error) && $flashes === [] && $redirects === [], 'Database failure was hidden or marked complete');
} elseif ($mode === 'csrf') {
    check($error === 'Session expired. Please try again.' && $dbCalls === 0 && $calls === [], 'CSRF rejection allowed upgrade work');
} else {
    $needsConnection = $missingReview || $missingEventTable || in_array($mode,['missing-vp3_companion_queue_views','missing-vp3_card_scan_emails','missing-vp3_contact_followup_drafts','missing-vp3_card_events','missing-vp3_event_card_scans','missing-vp3_contact_meeting_notes','missing-vp3_contact_card_backs','missing-vp3_companion_players','missing-vp3_contact_cards'],true) || $missingShotList || $missingTrip || $missingRoughCut || $missingDeskTasks || str_starts_with($mode,'missing-vp3_phone_test_') || isset($partialSpeech[$mode]) || $missingYouTube || $missingHardware || $missingGithubCalls || $missingGithubChat || $missingGithubCi || str_starts_with($mode,'missing-vp3_canvas_image_chat_') || str_starts_with($mode,'missing-vp3_call_') || str_starts_with($mode,'missing-vp3_coding_canvas_image_') || str_starts_with($mode,'missing-profile_visitor_reply_') || str_starts_with($mode,'missing-profile_reply_followthrough') || in_array($mode,['missing-phone_browser_account_settings_v1','missing-phone_return_schedules_v1','missing-phone_callback_reminder_receipts_v1','missing-phone_callback_dismissals_v1','missing-phone_caller_name_settings_v1','missing-agent_motion_samples_v1','missing-ai-service-usage','missing-coding-canvas','missing-replacement-pending-index','missing-operator-dispatch-index','missing-scene-due-index','missing-canvas-source-index','missing-profile_event_clock_activation_v1','missing-vp3_profile_canvases_v1','missing-profile_agent_response_settings_v1','missing-profile_agent_owner_requests_v1','missing-profile_browser_voice_turns_v1','missing-profile_browser_phone_events_v1'],true);
    check(!$complete && $dbCalls === ($needsConnection?1:0) && $calls === [], 'Missing required storage was marked ready or GET performed migrations');
    check(str_contains($html, 'Run Upgrade'), 'Missing required storage must expose the upgrade control');
    if($missingDeskTasks)check(!table_exists(substr($mode,8))&&vp3_desk_ready_v1($fixture),'Missing follow-through storage must leave the existing desk installed and show the upgrade control');
    if($missingGithubCalls)check(!vp3_github_escalations_ready_v1($fixture)&&!table_exists(substr($mode,8)),'GitHub escalation GET must report missing storage without installing it');
    if($missingGithubCi){$ready=match(substr($mode,8)){'agent_github_releases_v1'=>vp3_github_releases_ready_v1($fixture),'agent_github_linked_plans_v1','homeserver_linked_release_evidence_v1'=>vp3_github_linked_ready_v1($fixture),default=>vp3_github_ci_ready_v1($fixture)};check(!$ready&&!table_exists(substr($mode,8)),'CI/release GET must not install storage');}
    if($missingGithubChat)check(!vp3_chat_github_watches_ready_v1($fixture)&&!table_exists(substr($mode,8)),'GitHub Chat GET must report missing storage without installing it');
}
check($fixture->query('SELECT value FROM existing_content')->fetchColumn() === 'preserve me', 'Upgrade changed existing content');
echo 'PASS '.$mode."\n";
