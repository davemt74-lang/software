<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_permission('users.manage');
require_once __DIR__ . '/includes/vp3-public.php';
header('Cache-Control: private, no-store');
// Browser navigation gets a small shell. The independent read and the
// no-script route share the original full readiness check. Only a verified
// form submission is allowed to run the migration.
$upgradeLanding=$_SERVER['REQUEST_METHOD']==='GET' && !isset($_GET['check'])
    && str_contains((string)($_SERVER['HTTP_ACCEPT']??''),'text/html');
if(!$upgradeLanding){
require_once __DIR__.'/includes/annotated-onboarding-v1.php';
require_once __DIR__.'/includes/annotated-limits-v1.php';
require_once __DIR__.'/includes/media-library-lyrics.php';
require_once __DIR__.'/includes/agent-discovery-schema-v1.php';
require_once __DIR__.'/includes/companion-tools-schema.php';
require_once __DIR__.'/includes/agent-specialist-installer-v1.php';
require_once __DIR__.'/includes/agent-owner-decisions-v6.php';
require_once __DIR__.'/includes/music-chat-library-v1.php';
require_once __DIR__.'/includes/stoneward-operations-v1.php';
require_once __DIR__.'/includes/music-preferences-v1.php';
require_once __DIR__.'/includes/music-session-v1.php';
require_once __DIR__.'/includes/agent-media-research-v1.php';
require_once __DIR__.'/includes/music-performance-v1.php';
require_once __DIR__.'/includes/music-catalog-review-v1.php';
require_once __DIR__.'/includes/music-intake-v1.php';
require_once __DIR__.'/includes/music-folder-v1.php';
require_once __DIR__.'/includes/music-stem-recovery-v1.php';
require_once __DIR__.'/includes/stem-soundbase-schema.php';
require_once __DIR__.'/includes/agent-operator-owner-phone-v1.php';
require_once __DIR__.'/includes/agent-phone-shell-v1.php';
require_once __DIR__.'/includes/phone-test-mode-v1.php';
require_once __DIR__ . '/includes/phone-tracking-v1.php';
require_once __DIR__ . '/includes/phone-agent-workspace-schema-v1.php';
require_once __DIR__ . '/includes/phone-tracking-chat-v1.php';
require_once __DIR__ . '/includes/ai-service-usage-v1.php';
require_once __DIR__ . '/includes/agent-connection-gmail-inbox-initial-v1.php';
require_once __DIR__ . '/includes/agent-email-triage-v1.php';
require_once __DIR__ . '/includes/agent-email-preferences-schema-v1.php';
require_once __DIR__ . '/includes/agent-gmail-documents-schema-v1.php';
require_once __DIR__ . '/includes/gmail-email-capture-schema-v1.php';
require_once __DIR__ . '/includes/chat-sources-schema-v1.php';
require_once __DIR__ . '/includes/agent-github-watches-schema-v1.php';
require_once __DIR__ . '/includes/chat-github-watches-schema-v1.php';
require_once __DIR__ . '/includes/agent-github-repairs-schema-v1.php';
require_once __DIR__ . '/includes/agent-github-retries-schema-v1.php';
require_once __DIR__ . '/includes/chat-github-dependencies-schema-v1.php';
require_once __DIR__ . '/includes/github-ci-insights-schema-v1.php';
require_once __DIR__ . '/includes/github-release-schema-v1.php';
require_once __DIR__ . '/includes/github-release-coordination-schema-v1.php';
require_once __DIR__ . '/includes/github-release-installation-v1.php';
require_once __DIR__ . '/includes/agent-github-webhooks-schema-v1.php';
require_once __DIR__ . '/includes/agent-github-escalations-schema-v1.php';
require_once __DIR__ . '/includes/agent-connection-gmail-inbox-activity-v1.php';
require_once __DIR__ . '/includes/coding-canvas-store-v1.php';
require_once __DIR__ . '/includes/coding-canvas-source-v1.php';
require_once __DIR__ . '/includes/coding-canvas-command-grants-v1.php';
require_once __DIR__ . '/includes/coding-canvas-publishing-v1.php';
require_once __DIR__ . '/includes/profile-canvases-v1.php';
require_once __DIR__ . '/includes/hardware-builds-v1.php';
require_once __DIR__ . '/includes/hardware-store-payments-v1.php';
require_once __DIR__ . '/includes/hardware-owned-v1.php';
require_once __DIR__ . '/includes/hardware-device-v1.php';
require_once __DIR__ . '/includes/media-collections-v1.php';
require_once __DIR__ . '/includes/profile-image-catalog-v1.php';
require_once __DIR__ . '/includes/profile-image-edit-v1.php';
require_once __DIR__ . '/includes/profile-agent-knowledge-v1.php';
require_once __DIR__ . '/includes/profile-browser-phone-schema-v1.php';
require_once __DIR__ . '/includes/profile-browser-voice-schema-v1.php';
require_once __DIR__ . '/includes/profile-response-followthrough-v1.php';
require_once __DIR__ . '/includes/profile-visitor-replies-v1.php';
require_once __DIR__ . '/includes/profile-visitor-replies-crm-v1.php';
require_once __DIR__ . '/includes/profile-reply-followthrough-schema-v1.php';
require_once __DIR__.'/includes/social-feed-v1.php';
require_once __DIR__ . '/includes/cognitive-memory-v570.php';
require_once __DIR__ . '/includes/homeserver-account-pairing-v1210.php';
require_once __DIR__ . '/includes/homeserver-scheduling-connector-v620.php';
require_once __DIR__ . '/includes/homeserver-commerce-agent-v1000.php';
require_once __DIR__ . '/includes/homeserver-https-relay-v1300.php';
require_once __DIR__ . '/includes/homeserver-transient-schema-v1.php';
require_once __DIR__ . '/includes/homeserver-shared-agent-v210.php';
require_once __DIR__ . '/includes/browser-memory-v2170.php';
require_once __DIR__ . '/includes/browser-execution-v2180.php';
require_once __DIR__ . '/includes/browser-delegation-v2190.php';
require_once __DIR__ . '/includes/browser-agent-runtime-v2200.php';
require_once __DIR__ . '/includes/browser-web-interaction-v2210.php';
require_once __DIR__ . '/includes/browser-multisite-v2220.php';
require_once __DIR__ . '/includes/browser-research-save-v2230.php';
require_once __DIR__ . '/includes/chat-browser-research-v1.php';
require_once __DIR__ . '/includes/browser-transaction-safety-v2240.php';
require_once __DIR__ . '/includes/browser-transaction-outcome-v2250.php';
require_once __DIR__ . '/includes/browser-transaction-continuity-v2260.php';
require_once __DIR__ . '/includes/browser-transaction-intelligence-v2270.php';
require_once __DIR__ . '/includes/browser-transaction-control-v2280.php';
require_once __DIR__ . '/includes/extension-notifications-v2140.php';
require_once __DIR__ . '/includes/artist-listening.php';
require_once __DIR__ . '/includes/artist-listening-transcript.php';
require_once __DIR__ . '/includes/studio-participants.php';
require_once __DIR__ . '/includes/studio-voice-profile.php';
require_once __DIR__ . '/includes/onboarding-intelligence.php';
require_once __DIR__ . '/includes/user-calendar-v1300.php';
require_once __DIR__ . '/includes/agent-work-control-v173.php';
require_once __DIR__ . '/includes/agent-work-dependencies-v174.php';
require_once __DIR__ . '/includes/agent-objective-verification-v176.php';
require_once __DIR__ . '/includes/agent-objective-memory-v177.php';
require_once __DIR__ . '/includes/agent-goal-strategy-v1710.php';
require_once __DIR__ . '/includes/agent-goal-planning-v1711.php';
require_once __DIR__ . '/includes/agent-goal-review-v1714.php';
require_once __DIR__ . '/includes/cognitive-budget-governance-v2560.php';
require_once __DIR__ . '/includes/cognitive-value-roi-v2570.php';
require_once __DIR__ . '/includes/cognitive-decision-calibration-v2580.php';
require_once __DIR__ . '/includes/video-meetings-agenda-v18140.php';
require_once __DIR__ . '/includes/video-meetings-actions-v18150.php';
require_once __DIR__ . '/includes/video-meetings-followthrough-intelligence-v18160.php';
require_once __DIR__ . '/includes/video-meetings-outcome-learning-v18170.php';
require_once __DIR__ . '/includes/video-meetings-adaptive-planning-v18180.php';
require_once __DIR__ . '/includes/video-meetings-plan-action-handoff-v18190.php';
require_once __DIR__ . '/includes/video-meetings-followthrough-verification-v18200.php';
require_once __DIR__ . '/includes/video-meetings-cross-meeting-continuity-v18210.php';
require_once __DIR__ . '/includes/video-meetings-closure-recurring-continuity-v18220.php';
require_once __DIR__ . '/includes/phone-cloud-v100.php';
require_once __DIR__ . '/includes/phone-sms-v110.php';
require_once __DIR__ . '/includes/phone-sms-outbound-v120.php';
require_once __DIR__ . '/includes/phone-voice-v130.php';
require_once __DIR__ . '/includes/phone-voice-conversation-v140.php';
require_once __DIR__ . '/includes/phone-voice-stream-v150.php';
require_once __DIR__ . '/includes/phone-worker-health-v171.php';
require_once __DIR__ . '/includes/profile-event-clock-v1.php';
require_once __DIR__ . '/includes/profile-agent-handoff-pa3.php';
require_once __DIR__ . '/includes/profile-owner-drafts-v1.php';
require_once __DIR__ . '/includes/profile-calls-pa3c.php';
require_once __DIR__ . '/includes/profile-call-activity-pa3c.php';
require_once __DIR__ . '/includes/profile-visitor-speech-pa4a.php';
require_once __DIR__ . '/includes/profile-visit-music-v1.php';
require_once __DIR__ . '/includes/profile-attention-pa4b.php';
require_once __DIR__ . '/includes/profile-event-projection-pa4b.php';
require_once __DIR__ . '/includes/profile-conversation-checkout-pa5.php';
require_once __DIR__ . '/includes/connected-gelato-v1.php';
require_once __DIR__ . '/includes/connected-stoneward-v1.php';
require_once __DIR__ . '/includes/agent-media-stoneward-playback-v1.php';
require_once __DIR__ . '/includes/connected-sites-reports-v1.php';
require_once __DIR__ . '/includes/fitness-reports-v1.php';
require_once __DIR__ . '/includes/agent-chat-read-v1.php';
require_once __DIR__ . '/includes/agent-connections-v1.php';
require_once __DIR__ . '/includes/agent-development-v1.php';
require_once __DIR__ . '/includes/agent-connection-email-followup-v1.php';
require_once __DIR__ . '/includes/agent-connection-health-v1.php';
require_once __DIR__ . '/includes/agent-connection-youtube-consent-v1.php';
require_once __DIR__ . '/includes/agent-connection-youtube-playback-v1.php';
require_once __DIR__ . '/includes/agent-initiative-youtube-playlist-v1.php';
require_once __DIR__ . '/includes/agent-motion-training-v1.php';
}

function vp3_upgrade_complete(?PDO $schemaConnection = null,bool $previousBuild=false): bool
{
    return (string)setting('ai_haiku55_defaults_applied', '') === '1'
        && access_schema_ready()
        && subscription_schema_ready()
        && subscription_entitlements_v340_schema_ready()
        && vp3_system_apps_schema_ready_v120()
        && vp3_system_apps_agent_actions_schema_ready_v160()
        && vp3_cloud_hosting_schema_ready_v100()
        && vp3_cloud_hosting_v110_schema_ready()
        && vp3_cloud_hosting_v120_schema_ready()
        && vp3_cloud_hosting_agent_v130_schema_ready()
        && vp3_cloud_hosting_v150_schema_ready()
        && vp3_cloud_hosting_domains_v200_schema_ready()
        && workspace_team_v350_schema_ready()
        && ai_usage_accounting_v032_schema_ready()
        && column_exists('ai_execution_ledger','runtime_version')
        && column_exists('ai_execution_ledger','requested_route')
        && column_exists('ai_execution_ledger','attempted_route')
        && column_exists('ai_execution_ledger','actual_route')
        && column_exists('ai_execution_ledger','route_reason')
        && column_exists('ai_execution_ledger','fallback_reason')
        && vp3_radar_schema_ready()
        && vp3_agent_referral_schema_ready()
        && vp3_profile_webmcp_actions_schema_ready_v150()
        && subscription_self_service_schema_ready()
        && billing_schema_ready()
        && token_pack_schema_ready()
        && password_reset_schema_ready()
        && vp3_extension_schema_ready_v2000()
        && vp3_extension_device_token_schema_ready_v2100()
        && vp3_extension_notifications_schema_ready_v2140()
        && agent_event_schema_ready_v1920()
        && vp3_live_session_schema_ready_v2370()
        && homeserver_account_v1210_schema_ready()
        && homeserver_https_v1300_schema_ready()
        && homeserver_shared_v210_schema_ready()
        && homeserver_federated_v240_schema_ready()
        && homeserver_reconciliation_v246_schema_ready()
        && homeserver_contacts_v241_schema_ready()
        && homeserver_execution_v230_schema_ready()
        && homeserver_scheduling_v620_schema_ready()
        && homeserver_commerce_agent_v1000_schema_ready()
        && vp3_browser_memory_schema_ready_v2170()
        && vp3_browser_execution_schema_ready_v2180()
        && vp3_browser_delegation_schema_ready_v2190()
        && vp3_browser_runtime_schema_ready_v2200()
        && vp3_browser_web_schema_ready_v2210()
        && vp3_browser_multisite_schema_ready_v2220()
        && vp3_browser_research_schema_ready_v2230()
        && vp3_browser_transaction_schema_ready_v2240()
        && vp3_browser_outcome_schema_ready_v2250()
        && vp3_browser_continuity_schema_ready_v2260()
        && vp3_browser_intelligence_schema_ready_v2270()
        && vp3_browser_control_schema_ready_v2280()
        && permission_v105_playlist_permission_ready()
        && personal_capability_seeded_v242()
        && personal_capability_schema_ready_v242()
        && vp3_plugin_schema_ready_v320()
        && tracky_cloud_v270_schema_ready()
        && vp3_plugin_lifecycle_v360_ready()
        && vp3_connected_sites_schema_ready_v100()
        && campaigns_rewards_schema_ready_v100()
        && campaigns_rewards_platform_schema_ready_v100()
        && campaigns_rewards_journey_release_schema_ready_v123()
        && campaigns_rewards_journey_operations_schema_ready_v124()
        && campaigns_rewards_decision_schema_ready_v125()
        && vp3_social_schema_ready_v320()
        && vp3_human_messaging_v370_ready()
        && vp3_browser_share_schema_ready_v2010()
        && vp3_browser_share_media_schema_ready_v2040()
        && vp3_browser_source_feed_schema_ready_v2050()
        && vp3_research_schema_ready_v2060()
        && vp3_live_room_schema_ready_v2070()
        && vp3_browser_trust_schema_ready_v2080()
        && vp3_search_schema_ready_v2090()
        && midi_v217_schema_ready()
        && (string)setting('midi_permissions_seed_v217','') === '1'
        && artist_listening_v172_schema_ready()
        && artist_listening_v237_schema_ready()
        && studio_participants_schema_ready()
        && studio_participants_local_consent_ready()
        && table_exists('vp3_ad_campaigns_v1')
        && table_exists('vp3_ad_likeness_v1')
        && table_exists('vp3_ad_shoppers')
        && table_exists('vp3_ad_muted_campaigns')
        && table_exists('vp3_try_on_looks')
        && table_exists('vp3_try_on_pairs')
        && table_exists('vp3_shopping_preferences')
        && table_exists('vp3_ad_considering_archives')
        && table_exists('vp3_ad_variants') && table_exists('vp3_ad_price_history')
        && table_exists('vp3_try_on_options') && table_exists('vp3_shopping_watches')
        && table_exists('vp3_participant_creative_photos_v1')
        && studio_voice_profile_schema_ready()
        && user_agent_system_schema_ready_v236()
        && vp3_phone_schema_ready_v100()
        && vp3_phone_sms_schema_ready_v110()
        && vp3_phone_sms_outbound_ready_v120()
        && vp3_phone_voice_schema_ready_v130()
        && vp3_phone_voice_ready_v140()
        && vp3_phone_stream_ready_v150()
        && vp3_phone_worker_health_ready_v171()
        && vp3_user_agent_lifecycle_schema_ready_v390()
        && vp3_agent_memory_scope_schema_ready_v410()
        && agent_scheduling_schema_ready_v430()
        && agent_calendar_sync_schema_ready_v500()
        && user_calendar_schema_ready_v1300()
        && user_calendar_recurrence_schema_ready_v1340()
        && agent_team_scheduling_schema_ready_v600()
        && agent_appointment_lifecycle_schema_ready_v700()
        && video_meeting_schema_ready_v1800()
        && video_meeting_transcription_schema_ready_v1800()
        && video_meeting_intelligence_schema_ready_v1820()
        && video_meeting_agenda_schema_ready_v18140()
        && video_meeting_action_schema_ready_v18150()
        && video_meeting_followthrough_intelligence_schema_ready_v18160()
        && video_meeting_outcome_learning_schema_ready_v18170()
        && video_meeting_adaptive_planning_schema_ready_v18180()
        && video_meeting_plan_action_schema_ready_v18190()
        && video_meeting_followthrough_verification_schema_ready_v18200()
        && video_meeting_continuity_schema_ready_v18210()
        && video_meeting_closure_schema_ready_v18220()
        && video_meeting_manual_schema_ready_v1830()
        && agent_commerce_schema_ready_v800()
        && table_exists('agent_product_launches_v1')
        && table_exists('agent_promotion_publications_v1')
        && table_exists('agent_promotion_clicks_v1')
        && table_exists('agent_promotion_orders_v1')
        && agent_paid_appointments_schema_ready_v800()
        && agent_work_control_schema_ready_v173()
        && agent_work_dependencies_schema_ready_v174()
        && agent_objective_verification_schema_ready_v176()
        && agent_objective_memory_schema_ready_v177()
        && agent_goal_strategy_schema_ready_v1710()
        && agent_goal_planning_schema_ready_v1711()
        && vp3_cognitive_autonomy_schema_ready_v2470()
        && vp3_cognitive_budget_schema_ready_v2560()
        && vp3_cognitive_value_schema_ready_v2570()
        && vp3_cognitive_decision_schema_ready_v2580()
        && agent_goal_review_schema_ready_v1714()
        && vp3_cognitive_schema_ready_v500()
        && vp3_cognitive_presentation_schema_ready_v510()
        && vp3_cognitive_feed_schema_ready_v530()
        && vp3_cognitive_learning_schema_ready_v540()
        && vp3_cognitive_planning_schema_ready_v550()
        && vp3_cognitive_orchestration_schema_ready_v560()
        && vp3_cognitive_memory_schema_ready_v570()
        && vp3_cognitive_memory_promotion_schema_ready_v2400()
        && vp3_cognitive_attention_schema_ready_v2410()
        && table_exists('homeserver_connections')
        && table_exists('homeserver_releases')
        && client_release_rollouts_schema_ready_v110()
        && client_release_health_schema_ready_v120()
        && client_release_incident_schema_ready_v130()
        && client_release_risk_schema_ready_v140()
        && client_release_readiness_schema_ready_v150()
        && client_fleet_schema_ready_v160()
        && client_release_automation_schema_ready_v170()
        && table_exists('homeserver_chat_sessions')
        && table_exists('agent_compute_preferences')
        && table_exists('agent_compute_overrides')
        && onboarding_intelligence_schema_ready()
        && user_data_usage_schema_ready_v236()
        && shared_knowledge_index_schema_ready_v236()
        && profile_agent_schema_ready()
        && table_exists('profile_chat_attachments_v1')
        && table_exists('profile_agent_handoff_owners_pa3')
        && table_exists('profile_agent_handoff_presence_pa3')
        && column_exists('profile_agent_handoff_presence_pa3','presence_sequence')
        && table_exists('profile_agent_handoff_conversations_pa3')
        && table_exists('profile_agent_handoff_turns_pa3')
        && column_exists('profile_agent_handoff_turns_pa3','accepted_json')
        && column_exists('profile_agent_handoff_turns_pa3','conversation_epoch')
        && table_exists('profile_agent_handoff_deliveries_pa3')
        && table_exists('profile_agent_handoff_operations_pa3')
        && table_exists('profile_calls_pa3c')
        && column_exists('profile_calls_pa3c','provider_snapshot')
        && column_exists('profile_calls_pa3c','binding_hash')
        && column_exists('profile_calls_pa3c','provider_started_at_ms')
        && column_exists('profile_calls_pa3c','cleanup_run_id')
        && column_exists('profile_calls_pa3c','cleanup_proof_json')
        && column_exists('profile_calls_pa3c','cleanup_generation')
        && column_exists('profile_calls_pa3c','cleanup_revision')
        && column_exists('profile_calls_pa3c','provider_lease_until_ms')
        && column_exists('profile_calls_pa3c','assisted')
        && column_exists('profile_calls_pa3c','agent_name')
        && column_exists('profile_calls_pa3c','agent_worker_name')
        && table_exists('profile_call_slots_pa3c')
        && table_exists('profile_call_operations_pa3c')
        && column_exists('profile_call_operations_pa3c','result_json')
        && table_exists('profile_call_deliveries_pa3c')
        && column_exists('team_user_presence','agent_assisted_phone_chat_enabled')
        && table_exists('profile_call_assistance_pa3c')
        && table_exists('profile_call_research_pa3c')
        && table_exists('profile_visitor_voices_pa4a')
        && table_exists('profile_speech_items_pa4a')
        && table_exists('profile_speech_attempts_pa4a')
        && table_exists('profile_visit_turns_v1')
        && table_exists('profile_visit_music_v1')
        && table_exists('profile_attention_operations_pa4b')
        && table_exists('profile_attention_deliveries_pa4b')
        && table_exists('profile_event_projections_pa4b')
        && table_exists('profile_conversation_checkouts_pa5')
        && crm_v180_schema_ready()
        && artist_workspace_v181_schema_ready()
        && music_workspace_release_schema_v330_ready()
        && music_workspace_resources_v330_schema_ready()
        && artist_media_v182_schema_ready()
        && artist_posts_v183_schema_ready()
        && artist_shows_v184_schema_ready()
        && artist_music_v185_schema_ready()
        && table_exists('social_feed_posts_v1')
        && table_exists('tv_watching_state_v1')
        && table_exists('tv_watching_records_v1')
        && table_exists('agent_reminders_v1')
        && table_exists('agent_reminder_occurrences_v1')
        && table_exists('agent_reminder_turns_v1')
        && table_exists('agent_reminder_context_v1')
        && table_exists('agent_task_lists_v1')
        && table_exists('agent_place_lists_v1')
        && table_exists('agent_place_list_items_v1')
        && table_exists('agent_trip_checklist_visits_v1')
        && table_exists('agent_trip_checklist_returns_v1')
        && table_exists('agent_task_research_questions_v1')
        && table_exists('agent_trip_list_offers_v1')
        && table_exists('agent_trip_list_dwell_v1')
        && table_exists('agent_place_list_phone_v1')
        && table_exists('agent_item_places_v1')
        && table_exists('agent_item_place_notice_v1')
        && table_exists('agent_task_research_interest_v1')
        && table_exists('agent_task_list_items_v1')
        && table_exists('agent_task_list_actions_v1')
        && table_exists('agent_task_list_settings_v4')
        && table_exists('agent_task_replacement_prefs_v1')
        && table_exists('agent_task_replacement_pickups_v1')
        && table_exists('specialist_training_shopping_v1')
        && table_exists('agent_shopping_recaps_v1')
        && table_exists('agent_task_replacement_photos_v1')
        && table_exists('agent_task_replacements_v1')
        && table_exists('agent_task_list_assignments_v4')
        && table_exists('agent_task_list_phone_prefs_v4')
        && table_exists('agent_task_list_reminders_v4')
        && table_exists('agent_task_list_events_v4')
        && table_exists('agent_task_controls_v1')
        && table_exists('agent_task_reminder_links_v1')
        && table_exists('agent_task_control_requests_v1')
        && table_exists('agent_reminder_delivery_events_v2')
        && table_exists('agent_reminder_followup_rules_v2')
        && table_exists('agent_reminder_followup_state_v2')
        && table_exists('agent_reminder_worker_health_v2')
        && table_exists('agent_task_templates_v3')
        && table_exists('agent_task_routines_v3')
        && table_exists('agent_task_cycles_v3')
        && table_exists('agent_task_phone_shares_v3')
        && table_exists('agent_task_phone_activity_v3')
        && table_exists('agent_task_phone_item_authors_v1')
        && table_exists('agent_participant_settings_v1')
        && table_exists('agent_participant_grants_v1')
        && table_exists('agent_participant_presence_v1')
        && table_exists('agent_participant_observers_v1')
        && table_exists('user_agent_voice_preferences')
        && ($schemaConnection ??= db()) instanceof PDO
        && vp3_annotated_onboarding_ready_v1($schemaConnection)
        && vp3_annotated_limits_ready_v1($schemaConnection)
        && vp3_specialist_install_complete_v1($schemaConnection)
        && music_song_metadata_v1_schema_ready($schemaConnection)
        && music_listening_v1_schema_ready($schemaConnection)
        && music_provider_v1_schema_ready($schemaConnection)
        && music_provider_publish_schema_ready($schemaConnection)
        && music_provider_catalog_sync_ready($schemaConnection)
        && table_exists('music_hosting_batches_v1')
        && in_array('pending_catalog_json',music_provider_v1_columns($schemaConnection,'music_hosting_cards_v1'),true)
        && music_connect_ready($schemaConnection)
        && music_connect_v2_ready($schemaConnection)
        && vp3_music_chat_ready_v1($schemaConnection)
        && vp3_music_preferences_ready_v1($schemaConnection)
        && vp3_music_session_ready_v1($schemaConnection)
        && vp3_media_research_ready_v1($schemaConnection)
        && vp3_music_performance_ready_v1($schemaConnection)
        && music_catalog_review_ready_v1($schemaConnection)
        && music_intake_ready_v1($schemaConnection)
        && music_folder_ready_v1($schemaConnection)
        && music_stem_recovery_ready_v1($schemaConnection)
        && stem_soundbase_ready($schemaConnection)
        && vp3_phone_sms_assignment_schema_ready_v111($schemaConnection)
        && vp3_phone_workspace_schema_ready_v1($schemaConnection)
        && vp3_phone_browser_settings_ready_v1($schemaConnection)
        && vp3_discovery_ready_v1($schemaConnection)
        && vp3_phone_caller_names_ready_v1($schemaConnection)
        && vp3_phone_return_links_ready_v1($schemaConnection)
        && table_exists('phone_callback_dismissals_v1')
        && table_exists('phone_callback_reminder_receipts_v1')
        && vp3_phone_test_ready_v1($schemaConnection)
        && vp3_call_review_ready_v1($schemaConnection)
        && table_exists('phone_operator_decisions_v1')
        && vp3_profile_phone_ready_v1($schemaConnection)
        && vp3_profile_responses_ready_v1($schemaConnection)
        && vp3_profile_knowledge_ready_v1($schemaConnection)
        && vp3_profile_browser_phone_ready_v1($schemaConnection)
        && vp3_profile_browser_voice_ready_v1($schemaConnection)
        && vp3_profile_response_followthrough_ready_v1($schemaConnection)
        && vp3_profile_visitor_replies_ready_v1($schemaConnection)
        && vp3_profile_visitor_replies_crm_ready_v1($schemaConnection)
        && vp3_profile_reply_followthrough_ready_v1($schemaConnection)
        && vp3_agent_phone_shell_ready_v1($schemaConnection)
        && vp3_managed_control_ready_v1($schemaConnection)
        && vp3_managed_recording_ready_v1($schemaConnection)
        && vp3_native_dialthrough_ready_v1($schemaConnection)
        && vp3_phone_recording_schema_ready_v1($schemaConnection)
        && vp3_operator_objectives_ready_v1($schemaConnection)
        && vp3_phone_voicemail_ready_v1($schemaConnection)
        && vp3_operator_auto_call_schema_ready_v1($schemaConnection)
        && vp3_operator_outreach_schema_ready_v1($schemaConnection)
        && vp3_operator_outreach_diagnostics_ready_v1($schemaConnection)
        && schema_metadata_index_exists($schemaConnection,'agent_task_replacements_v1','idx_agent_task_replacements_v1_pending')
        && schema_metadata_index_exists($schemaConnection,'phone_operator_scheduled_assignments_v1','idx_operator_due_v1')
        && schema_metadata_index_exists($schemaConnection,'phone_operator_occurrences_v1','idx_operator_dispatch_v1')
        && schema_metadata_index_exists($schemaConnection,'phone_recording_jobs_v1','idx_phone_recording_call_jobs_v1')
        && vp3_operator_live_schema_ready_v1($schemaConnection)
        && vp3_operator_live_controls_ready_v1($schemaConnection)
        && VP3OperatorOwnerPhoneV1::ready($schemaConnection)
        && schema_metadata_table_exists($schemaConnection,'vp3_contact_cards') && schema_metadata_table_exists($schemaConnection,'vp3_companion_players')
        && schema_metadata_table_exists($schemaConnection,'vp3_card_scan_emails') && schema_metadata_table_exists($schemaConnection,'vp3_contact_followup_drafts') && schema_metadata_table_exists($schemaConnection,'vp3_card_events') && schema_metadata_table_exists($schemaConnection,'vp3_event_card_scans') && schema_metadata_table_exists($schemaConnection,'vp3_contact_meeting_notes') && schema_metadata_table_exists($schemaConnection,'vp3_contact_card_backs') && schema_metadata_table_exists($schemaConnection,'vp3_companion_queue_views')
        && vp3_phone_contact_details_schema_ready_v1($schemaConnection)
        && vp3_ai_service_usage_ready_v1($schemaConnection)
        && vp3_ai_service_usage_specialist_ready_v1($schemaConnection)
        && vp3_coding_canvas_ready_v1($schemaConnection)
        && vp3_coding_canvas_visibility_ready_v1($schemaConnection)
        && vp3_coding_canvas_source_ready_v1($schemaConnection)
        && vp3_coding_canvas_checks_ready_v1($schemaConnection)
        && vp3_coding_canvas_response_ready_v1($schemaConnection)
        && vp3_coding_canvas_images_ready_v1($schemaConnection)
        && vp3_coding_canvas_command_grants_ready_v1($schemaConnection)
        && vp3_coding_canvas_source_grants_ready_v1($schemaConnection)
        && vp3_coding_canvas_publishing_ready_v1($schemaConnection)
        && vp3_profile_canvases_ready_v1($schemaConnection)
        && vp3_hardware_builds_ready_v1($schemaConnection)
        && vp3_hardware_store_ready_v1($schemaConnection)
        && vp3_hardware_store_payment_ready_schema_v1($schemaConnection)
        && vp3_hardware_owned_ready_v1($schemaConnection)
        && vp3_device_ready_v1($schemaConnection)
        && table_exists('music_history_hidden_v1')
        && vp3_lyrics_ready($schemaConnection)
        && vp3_media_collections_ready_v1($schemaConnection)
        && vp3_profile_image_catalog_ready_v1($schemaConnection)
        && vp3_profile_image_edit_ready_v1($schemaConnection)
        && chat_settings_schema_ready_v237($schemaConnection)
        && chat_settings_agent_orb_shape_schema_ready_v237($schemaConnection)
        && chat_settings_agent_auto_greet_schema_ready_v237($schemaConnection)
        && homeserver_https_v1300_transient_ready($schemaConnection)
        && vp3_chat_read_schema_ready_v1($schemaConnection)
        && agent_connections_schema_ready_v1($schemaConnection)
        && vp3_dev_schema_ready_v1($schemaConnection)
        && agent_connection_email_sender_watch_ready_v1($schemaConnection)
        && agent_connection_gmail_inbox_storage_ready_v1($schemaConnection)
        && agent_connection_gmail_inbox_initial_ready_v1($schemaConnection)
        && agent_email_running_report_ready_v1($schemaConnection)
        && agent_email_running_report_failure_ready_v1($schemaConnection)
        && agent_email_running_report_specialist_ready_v1($schemaConnection)
        && agent_email_matters_ready_v1($schemaConnection)
        && agent_email_triage_ready_v1($schemaConnection)
        && agent_connection_gmail_inbox_sync_ready_v1($schemaConnection,true)
        && agent_connection_gmail_inbox_activity_ready_v1($schemaConnection)
        && agent_connection_gmail_github_storage_ready_v1($schemaConnection)
        && agent_connection_health_schema_ready_v1($schemaConnection)
        && agent_connection_youtube_consent_ready_v1($schemaConnection)
        && vp3_youtube_playback_ready_v1($schemaConnection)
        && vp3_youtube_watch_ready_v1($schemaConnection)
        && vp3_youtube_playhead_ready_v1($schemaConnection)
        && vp3_youtube_playlists_ready_v1($schemaConnection)
        && vp3_youtube_picks_ready_v1($schemaConnection)
        && agent_connection_youtube_quota_ready_v1($schemaConnection)
        && agent_connection_youtube_results_ready_v1($schemaConnection)
        && vp3_initiative_youtube_playlist_ready_v1($schemaConnection)
        && vp3_profile_call_activity_schema_ready_pa3c($schemaConnection)
        && vp3_phone_schema_ready_v1($schemaConnection)
        && schema_metadata_index_exists($schemaConnection,'vp3_phone_video_scenes_v1','vp3_scene_due')
        && vp3_phone_trip_guest_ready_v1($schemaConnection)
        && vp3_trip_pickup_ready_v1($schemaConnection)
        && vp3_past_stop_ready_v1($schemaConnection)
        && vp3_phone_trip_stop_history_ready_v1($schemaConnection)
        && schema_metadata_column_exists($schemaConnection,'vp3_phone_trip_stops_v1','queue_json')
        && vp3_phone_communication_ready_v1($schemaConnection)
        && vp3_phone_information_ready_v1($schemaConnection)
        && vp3_phone_information_delete_ready_v1($schemaConnection)
        && vp3_request_thread_ready_v1($schemaConnection)
        && vp3_phone_checkin_ready_v1($schemaConnection)
        && vp3_phone_file_ready_v1($schemaConnection)
        && vp3_phone_dialer_ready_v1($schemaConnection)
        && vp3_phone_handoff_ready_v1($schemaConnection)
        && vp3_phone_push_ready_v1($schemaConnection)
        && vp3_phone_push_delivery_ready_v1($schemaConnection)
        && vp3_phone_notification_ready_v1($schemaConnection)
        && vp3_phone_agent_workspace_ready_v1($schemaConnection)
        && vp3_phone_agent_device_grants_ready_v1($schemaConnection)
        && vp3_phone_agent_workspace_worker_ready_v1($schemaConnection)
        && schema_metadata_column_exists($schemaConnection,'vp3_phone_agent_ingestion_v1','scan_positions')
        && schema_metadata_table_exists($schemaConnection,'vp3_alert_targets_v4')
        && schema_metadata_column_exists($schemaConnection,'vp3_main_receipts_v2','delivery_code')
        && vp3_phone_agent_email_calls_ready_v1($schemaConnection)
        && agent_email_preferences_ready_v1($schemaConnection)
        && agent_gmail_documents_ready_v1($schemaConnection)
        && gmail_email_capture_ready_v1($schemaConnection)
        && vp3_chat_sources_ready_v1($schemaConnection)
        && vp3_github_watches_ready_v1($schemaConnection)
        && vp3_github_webhooks_ready_v1($schemaConnection)
        && vp3_github_escalations_ready_v1($schemaConnection)
        && vp3_chat_github_watches_ready_v1($schemaConnection)
        && vp3_github_repairs_ready_v1($schemaConnection)
        && vp3_github_retries_ready_v1($schemaConnection)
        && vp3_github_dependencies_ready_v1($schemaConnection)
        && vp3_github_ci_ready_v1($schemaConnection)
        && vp3_github_releases_ready_v1($schemaConnection)
        && vp3_github_linked_ready_v1($schemaConnection)
        && vp3_phone_camera_ready_v1($schemaConnection)
        && vp3_phone_media_ready_v1($schemaConnection)
        && vp3_phone_media_review_ready_v1($schemaConnection)
        && table_exists('vp3_video_rough_cut_saves_v1')
        && table_exists('vp3_video_exports_v1')
        && table_exists('vp3_video_export_chat_v1')
        && vp3_production_ready_v1($schemaConnection)
        && vp3_story_shot_ready_v1($schemaConnection)
        && schema_metadata_table_exists($schemaConnection,'vp3_shot_match_frames_v1')
        && schema_metadata_table_exists($schemaConnection,'vp3_specialist_events_v1')
        && schema_metadata_column_exists($schemaConnection,'vp3_ob1_decisions_v4','due_epoch')
        && schema_metadata_column_exists($schemaConnection,'vp3_role_journal_v3','superseded_by')
        && vp3_role_delivery_schema_ready_v8($schemaConnection)
        && vp3_owner_ready_v6($schemaConnection)
        && vp3_owner_evidence_ready_v8($schemaConnection)
        && vp3_attention_ready_v8($schemaConnection)
        && schema_metadata_index_exists($schemaConnection,'vp3_report_attention_v8','attention_due_v8')
        && schema_metadata_table_exists($schemaConnection,'vp3_finding_deferrals_v1')
        && vp3_pickup_ready_v1($schemaConnection)
        && schema_metadata_table_exists($schemaConnection,'vp3_shot_take_frames_v1')
        && vp3_desk_ready_v1($schemaConnection)
        && vp3_desk_video_ready_v1($schemaConnection)
        && vp3_desk_video_revisions_ready_v1($schemaConnection)
        && vp3_desk_video_review_work_ready_v1($schemaConnection)
        && schema_metadata_table_exists($schemaConnection,'vp3_desk_delivery_receipts_v1')
        && schema_metadata_column_exists($schemaConnection,'vp3_desk_tasks_v1','repeat_days')
        && schema_metadata_column_exists($schemaConnection,'vp3_desk_tasks_v1','priority')
        && vp3_desk_tasks_ready_v1($schemaConnection)
        && vp3_desk_task_handoffs_ready_v1($schemaConnection)
        && vp3_desk_task_history_ready_v1($schemaConnection)
        && vp3_phone_editor_ready_v1($schemaConnection)
        && vp3_phone_camera_map_ready_v1($schemaConnection)
        && vp3_phone_record_ready_v1($schemaConnection)
        && vp3_phone_chat_schema_ready_v1($schemaConnection)
        && vp3_paired_phone_ready_v1($schemaConnection)
        && vp3_phone_posts_ready_v1($schemaConnection)
        && vp3_profile_owner_drafts_ready_v1($schemaConnection)
        && vp3_profile_speech_schema_ready_pa4a($schemaConnection)
        && vp3_profile_visit_turns_ready_v1($schemaConnection)
        && vp3_profile_visit_music_ready_v1($schemaConnection)
        && vp3_profile_attention_schema_ready_pa4b($schemaConnection)
        && vp3_profile_projection_schema_ready_pa4b($schemaConnection)
        && vp3_profile_event_clock_ready_v1($schemaConnection)
        && profile_promotion_capture_ready_v1($schemaConnection)
        && vp3_profile_checkout_schema_ready_pa5($schemaConnection)
        && vp3_gelato_schema_ready_v1($schemaConnection)
        && vp3_stoneward_schema_ready_v1($schemaConnection)
        && vp3_stoneward_playback_ready_v1($schemaConnection)
        && vp3_gelato_knowledge_ready_v1($schemaConnection)
        && vp3_connected_sites_report_ready_v1($schemaConnection)
        && vp3_motion_training_ready_v1($schemaConnection)
        && ($previousBuild || (vp3_fit_schema_ready_v1($schemaConnection) && vp3_fit_revisions_ready_v30($schemaConnection)))
        && ($previousBuild || sw_ops_ready($schemaConnection))
        && ($previousBuild || vp3_web_upgrade_ready_v1($schemaConnection ?? db()));
}

$error = '';
$complete=false;
if(!$upgradeLanding){
    if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('upgrade_check');
    $complete=vp3_upgrade_complete();
    if($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['check']??null)==='1' && ($_SERVER['HTTP_ACCEPT']??'')==='application/json'){
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['complete'=>$complete]);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Session expired. Please try again.';
    } else {
        try {
            $pdo = db();
            if (!$pdo instanceof PDO) throw new RuntimeException('Database connection is unavailable.');
            // A current catalog installation needs only the reporting
            // tables. Avoid account-wide backfills on that path or a retry.
            if (!$complete && vp3_upgrade_complete($pdo,true)) {
                if (!sw_ops_ready($pdo)) sw_ops_install($pdo);
            } elseif (!$complete) {
            ensure_access_schema();
            social_feed_schema_v1($pdo);
            subscription_ensure_schema();
            subscription_entitlements_v340_ensure_schema();
            vp3_specialist_management_ensure_schema_v1($pdo);
            vp3_specialist_management_migrate_existing_accounts_v1($pdo, 250);
                    artist_workspace_v104_ensure_schema();
            workspace_team_v350_ensure_schema();
            ai_usage_accounting_v032_ensure_schema();
            vp3_radar_ensure_schema();
            vp3_agent_referral_ensure_schema();
            vp3_profile_webmcp_actions_ensure_schema_v150($pdo);
            subscription_self_service_ensure_schema();
            billing_ensure_schema();
            token_pack_ensure_schema();
            password_reset_ensure_schema();
            vp3_extension_ensure_schema_v2000();
            vp3_extension_device_token_ensure_schema_v2100();
            vp3_extension_notifications_ensure_schema_v2140();
            agent_event_ensure_schema_v1920($pdo);
            require_once __DIR__.'/includes/specialist-events-v1.php';
            vp3_specialist_events_install_v1($pdo);
            vp3_live_session_ensure_schema_v2370($pdo);
            vp3_browser_memory_ensure_schema_v2170();
            vp3_browser_execution_ensure_schema_v2180();
            vp3_browser_delegation_ensure_schema_v2190();
            vp3_browser_runtime_ensure_schema_v2200();
            vp3_browser_web_ensure_schema_v2210();
            vp3_browser_multisite_ensure_schema_v2220();
            chat_settings_ensure_schema_v237($pdo);
            permission_v105_seed_playlist_permission();
            personal_capability_seed_v242();
            vp3_plugin_ensure_schema_v320();
            tracky_cloud_v270_ensure_schema($pdo);
            vp3_connected_sites_ensure_schema_v100($pdo);
            campaigns_rewards_ensure_schema_v100();
            vp3_social_ensure_schema_v320();
            vp3_human_messaging_v370_ensure_schema();
            vp3_browser_share_ensure_schema_v2010();
            vp3_browser_share_media_ensure_schema_v2040();
            vp3_browser_source_feed_ensure_schema_v2050();
            vp3_research_ensure_schema_v2060();
            capture_r4_ensure_schema($pdo);
            require_once __DIR__.'/includes/project-knowledge-r6.php';
            knowledge_r6_ensure_schema($pdo);
            require_once __DIR__.'/includes/project-knowledge-r7.php';
            knowledge_r7_ensure_schema($pdo);
            require_once __DIR__.'/includes/knowledge-actions-r8.php';
            knowledge_r8_ensure_schema($pdo);
            workspace_native_schema_v1($pdo);
            vp3_browser_research_ensure_schema_v2230();
            chat_research_schema_v1($pdo);
            vp3_browser_transaction_ensure_schema_v2240();
            vp3_browser_outcome_ensure_schema_v2250();
            vp3_browser_continuity_ensure_schema_v2260();
            vp3_browser_intelligence_ensure_schema_v2270();
            vp3_browser_control_ensure_schema_v2280();
            vp3_live_room_ensure_schema_v2070();
            vp3_browser_trust_ensure_schema_v2080();
            vp3_search_ensure_schema_v2090();
            vp3_annotated_onboarding_install_v1($pdo);
            vp3_annotated_limits_install_v1($pdo);
            midi_v217_ensure_schema();
            artist_listening_v172_ensure_schema();
            vp3_coding_canvas_schema_v1($pdo);
            vp3_coding_canvas_command_grants_install_v1($pdo);
            vp3_coding_canvas_publishing_install_v1($pdo);
            vp3_profile_canvases_install_v1($pdo);
            vp3_hardware_builds_install_v1($pdo);
            vp3_hardware_store_install_v1($pdo);
            vp3_hardware_store_payment_install_v1($pdo);
            vp3_hardware_owned_install_v1($pdo);
            vp3_device_install_v1($pdo);
            vp3_media_collections_install_v1($pdo);
            $pdo->exec("CREATE TABLE IF NOT EXISTS music_history_hidden_v1 (
                owner_id INT UNSIGNED NOT NULL,
                entry_ref VARBINARY(240) NOT NULL,
                PRIMARY KEY (owner_id,entry_ref),
                FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
            )".($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
            vp3_lyrics_install($pdo);
            vp3_profile_image_catalog_install_v1($pdo);
            artist_listening_v237_ensure_schema();
            studio_participants_ensure_schema();
            require_once __DIR__.'/includes/participant-creative-photos-v1.php';
            vp3_participant_creative_install($pdo);
            require_once __DIR__.'/includes/advertising-campaigns-v1.php';
            vp3_ad_install($pdo);
            require_once __DIR__.'/includes/agent-eyes-photoshoot.php';
            vp3_shoot_install($pdo);
            studio_voice_profile_ensure_schema();
            user_agent_system_ensure_schema_v236();
            vp3_chat_read_ensure_schema_v1($pdo);
            vp3_main_feed_install_v1($pdo);
            agent_connections_install_v1($pdo);
            vp3_dev_install_v1($pdo);
            agent_connection_health_install_v1($pdo);
            agent_connection_youtube_consent_schema_v1($pdo);
            agent_connection_youtube_quota_schema_v1($pdo);
            agent_connection_youtube_results_schema_v1($pdo);
            vp3_youtube_playback_install_v1($pdo);
            vp3_youtube_picks_install_v1($pdo);
            vp3_music_chat_schema_v1($pdo);
            vp3_music_preferences_schema_v1($pdo);
            vp3_music_session_schema_v1($pdo);
            vp3_media_research_schema_v1($pdo);
            vp3_music_performance_schema_v1($pdo);
            music_catalog_review_schema_v1($pdo);
            music_intake_schema_v1($pdo);
            music_folder_schema_v1($pdo);
            music_stem_recovery_schema_v1($pdo);
            stem_soundbase_install($pdo);
            vp3_phone_ensure_schema_v100($pdo);
            vp3_phone_sms_ensure_schema_v110($pdo);
            vp3_phone_sms_outbound_ensure_schema_v120($pdo);
            vp3_phone_voice_ensure_schema_v130($pdo);
            vp3_phone_voice_ensure_v140($pdo);
            vp3_phone_stream_ensure_v150($pdo);
            vp3_phone_worker_health_ensure_v171($pdo);
            vp3_phone_workspace_ensure_schema_v1($pdo);
            vp3_discovery_install_v1($pdo);
            require_once __DIR__.'/includes/specialist-training-first-list-v1.php';
            vp3_training_first_list_install_v1($pdo);
            require_once __DIR__.'/includes/specialist-training-calendar-v1.php';
            vp3_training_calendar_install_v1($pdo);
            vp3_phone_recording_ensure_schema_v1($pdo);
            vp3_operator_auto_call_ensure_schema_v1($pdo);
            vp3_operator_live_ensure_schema_v1($pdo);
            VP3OperatorOwnerPhoneV1::install($pdo);
            vp3_profile_phone_install_v1($pdo);
            agent_voice_preferences_schema($pdo);
            vp3_user_agent_lifecycle_ensure_schema_v390();
            vp3_agent_memory_scope_ensure_schema_v410();
            agent_scheduling_ensure_schema_v430();
            agent_calendar_sync_ensure_schema_v500();
            user_calendar_ensure_schema_v1300();
            agent_team_scheduling_ensure_schema_v600();
            agent_appointment_lifecycle_ensure_schema_v700();
            agent_commerce_ensure_schema_v800();
            agent_paid_appointments_ensure_schema_v800();

            agent_work_control_ensure_schema_v173($pdo);
            agent_work_dependencies_ensure_schema_v174($pdo);
            agent_objective_verification_ensure_schema_v176($pdo);
            agent_objective_memory_ensure_schema_v177($pdo);
            agent_goal_strategy_ensure_schema_v1710($pdo);
            agent_goal_planning_ensure_schema_v1711($pdo);
            vp3_cognitive_autonomy_ensure_schema_v2470($pdo);
            vp3_cognitive_budget_ensure_schema_v2560($pdo);
            vp3_cognitive_value_ensure_schema_v2570($pdo);
            vp3_cognitive_decision_ensure_schema_v2580($pdo);
            agent_goal_review_ensure_schema_v1714($pdo);
            vp3_cognitive_ensure_schema_v500($pdo);
            vp3_cognitive_presentation_ensure_schema_v510($pdo);
            vp3_cognitive_feed_ensure_schema_v530($pdo);
            vp3_cognitive_learning_ensure_schema_v540($pdo);
            vp3_cognitive_planning_ensure_schema_v550($pdo);
            vp3_cognitive_orchestration_ensure_schema_v560($pdo);
            vp3_cognitive_memory_ensure_schema_v570($pdo);
            vp3_cognitive_memory_promotion_ensure_schema_v2400($pdo);
            vp3_cognitive_attention_ensure_schema_v2410($pdo);
            homeserver_vp3_ensure_schema($pdo);
            vp3_system_apps_ensure_schema_v120($pdo);
                    vp3_cloud_hosting_ensure_schema_v100($pdo);
            vp3_system_apps_agent_actions_ensure_schema_v160($pdo);
            vp3_cloud_hosting_v110_ensure_schema($pdo);
            vp3_cloud_hosting_v120_ensure_schema($pdo);
            vp3_cloud_hosting_agent_v130_ensure_schema($pdo);
            vp3_cloud_hosting_domains_v200_ensure_schema($pdo);
            homeserver_account_v1210_ensure_schema($pdo);
            homeserver_scheduling_v620_ensure_schema($pdo);
            homeserver_commerce_agent_v1000_ensure_schema($pdo);
            homeserver_https_v1300_ensure_schema($pdo);
            homeserver_transient_schema_ensure_v1($pdo);
            homeserver_shared_v210_ensure_schema($pdo);
            homeserver_federated_v240_ensure_schema($pdo);
            homeserver_reconciliation_v246_ensure_schema($pdo);
            homeserver_contacts_v241_ensure_schema($pdo);
            homeserver_execution_v230_ensure_schema($pdo);
            chrome_extension_releases_ensure_schema($pdo);
            client_release_rollouts_ensure_schema_v110($pdo);
            client_release_health_ensure_schema_v120($pdo);
            client_release_incident_ensure_schema_v130($pdo);
            client_release_risk_ensure_schema_v140($pdo);
            client_release_readiness_ensure_schema_v150($pdo);
            client_fleet_ensure_schema_v160($pdo);
            client_release_automation_ensure_schema_v170($pdo);
            if (!homeserver_agent_v018_ensure_schema($pdo)) throw new RuntimeException('HomeServer Agent chat schema could not be installed.');
            agent_compute_v020_ensure_schema($pdo);
            agent_compute_v023_ensure_schema($pdo);
            vp3_user_llm_v1_schema($pdo);

            onboarding_intelligence_ensure_schema();
            user_data_usage_ensure_schema_v236();
            shared_knowledge_index_ensure_schema_v236();
            profile_agent_ensure_schema();
            vp3_profile_responses_install_v1($pdo);
            vp3_profile_knowledge_install_v1($pdo);
            vp3_profile_browser_phone_install_v1($pdo);
            vp3_profile_browser_voice_install_v1($pdo);
            vp3_profile_response_followthrough_install_v1($pdo);
            vp3_profile_visitor_replies_install_v1($pdo);
            vp3_profile_reply_followthrough_install_v1($pdo);
            vp3_profile_event_clock_install_v1($pdo);
            vp3_profile_handoff_ensure_schema_pa3($pdo);
            vp3_profile_image_edit_install_v1($pdo);
            vp3_profile_owner_drafts_ensure_schema_v1($pdo);
            vp3_phone_schema_v1($pdo);
            require_once __DIR__.'/includes/video-export-v1.php';
            vp3_video_export_install_v1($pdo);
            vp3_phone_chat_schema_v1($pdo);
            vp3_profile_call_ensure_schema_pa3c($pdo);
            vp3_profile_call_activity_ensure_schema_pa3c($pdo);
            vp3_profile_speech_ensure_schema_pa4a($pdo);
            vp3_profile_visit_music_install_v1($pdo);
            vp3_profile_attention_ensure_schema_pa4b($pdo);
            vp3_profile_projection_ensure_schema_pa4b($pdo);
            vp3_profile_checkout_ensure_schema_pa5($pdo);
            vp3_gelato_schema_v1($pdo);
            vp3_stoneward_schema_v1($pdo);
            vp3_stoneward_playback_schema_v1($pdo);
            vp3_gelato_knowledge_schema_v1($pdo);
            vp3_connected_sites_report_schema_v1($pdo);
            personal_capability_ensure_schema_v242();
            require_once __DIR__.'/includes/tv-watching-v1.php';
            tv_schema_v1($pdo);
            reminder_schema_v1($pdo);
            require_once __DIR__.'/includes/agent-task-lists-v1.php';
            vp3_task_lists_schema_v1($pdo);
            vp3_task_place_list_schema_v1($pdo);
            require_once __DIR__.'/includes/agent-task-controls-state-v1.php';
            vp3_task_controls_schema_v1($pdo);
            require_once __DIR__.'/includes/task-reminder-followthrough-v2.php';
            vp3_task_daily_schema_v2($pdo);
            require_once __DIR__.'/includes/task-routines-v3.php';
            vp3_task_routines_schema_v3($pdo);
            require_once __DIR__.'/includes/task-list-phone-shares-v3.php';
            vp3_task_phone_shares_schema_v3($pdo);
            require_once __DIR__.'/includes/task-list-followthrough-v4.php';
            vp3_task_ft_schema_v4($pdo);
            require_once __DIR__.'/includes/participant-updates-v1.php';
            vp3_participant_updates_schema_v1($pdo);
            require_once __DIR__.'/includes/agent-motion-training-v1.php';
            vp3_motion_training_schema_v1($pdo);
            crm_v180_ensure_schema();
            campaigns_rewards_platform_ensure_schema_v100($pdo);
            vp3_profile_visitor_replies_crm_install_v1($pdo);
            vp3_phone_caller_contacts_ensure_schema_v1($pdo);
            vp3_companion_tools_schema($pdo);
            campaigns_rewards_ensure_schema_v100($pdo);
            campaigns_rewards_journey_release_ensure_schema_v123($pdo);
            campaigns_rewards_journey_operations_ensure_schema_v124($pdo);
            campaigns_rewards_decision_ensure_schema_v125($pdo);
            campaigns_rewards_optimization_ensure_schema_v126($pdo);
            video_meeting_ensure_schema_v1800($pdo);
            video_meeting_transcription_ensure_schema_v1800($pdo);
            video_meeting_intelligence_ensure_schema_v1820($pdo);
            video_meeting_agenda_ensure_schema_v18140($pdo);
            video_meeting_action_ensure_schema_v18150($pdo);
            video_meeting_followthrough_intelligence_ensure_schema_v18160($pdo);
            video_meeting_outcome_learning_ensure_schema_v18170($pdo);
            video_meeting_adaptive_planning_ensure_schema_v18180($pdo);
            video_meeting_plan_action_ensure_schema_v18190($pdo);
            video_meeting_followthrough_verification_ensure_schema_v18200($pdo);
            video_meeting_continuity_ensure_schema_v18210($pdo);
            video_meeting_closure_ensure_schema_v18220($pdo);
            video_meeting_manual_ensure_schema_v1830($pdo);
            artist_workspace_v181_ensure_schema();
            vp3_plugin_migrate_legacy_v360($pdo);
            vp3_human_messaging_v370_migrate_legacy($pdo);
            music_workspace_release_schema_v330_ensure($pdo);
            // Do not rerun the old ownership inference over established mappings.
            if(!music_workspace_resources_v330_schema_ready($pdo))music_workspace_resources_v330_ensure_schema($pdo,false);
            artist_media_v182_ensure_schema();
            artist_posts_v183_ensure_schema();
            artist_shows_v184_ensure_schema();
            artist_music_v185_ensure_schema();
            $musicMetadataReport=music_song_metadata_v1_install($pdo);
            music_listening_v1_install($pdo);
            music_provider_v1_install($pdo);
            if($musicMetadataReport['open_issues']>0)flash('notice','Music metadata installed. '.$musicMetadataReport['open_issues'].' legacy catalog mappings need review; their existing tracks and listening history were preserved.');
            ai_haiku55_upgrade_defaults();
            }
            vp3_fit_install_v1($pdo);
            if (!vp3_web_upgrade_ready_v1($pdo)) vp3_web_install_v1($pdo);
            $complete = vp3_upgrade_complete($pdo);

            if ($complete) {
                vp3_github_release_upgrade_receipt_v1($pdo,__DIR__);
                flash('notice', 'VP3 database upgrade complete: subscriptions, composable product entitlements, canonical plugin lifecycle, canonical human messaging, Browser Companion device authentication + Browser Share backend + private rich media + Live Rooms/Cloak Mode + Source Change Intelligence + Claims + Moderation + Search & Discovery, durable Agent retirement, Agent-scoped Brain memory, native Agent Scheduling, unified User Calendar, external calendar synchronization, Team Scheduling, Appointment Lifecycle + Automation, Video Meetings + Meeting Intelligence + Meeting Agenda orchestration + Meeting Action execution + Follow-Through Intelligence + Meeting Outcome Learning + Adaptive Meeting Planning + Plan-to-Action Handoff + Follow-Through Verification & Closure + Cross-Meeting Continuity + Meeting Closure & Recurring Continuity + manual Calendar meetings, Paid Appointments, Agent Work Control + Dependencies, Objective Verification + Adaptive Replanning, Objective Memory + Outcome Learning, Goals + Strategy + Adaptive Roadmaps + Forecast Review Learning, VP3 Cognitive Runtime Core v5.00 + Cognitive Presentation v5.10 + Cognitive Feed Composition v5.30 + Cognitive Outcomes & Learning v5.40 + Proactive Planning & Suggested Actions v5.50 + Cognitive Plan Orchestration & Follow-Through v5.60 + Cognitive Memory & Cross-Time Continuity v5.70 + Unified Live Session & Event Foundation v23.70, canonical Agent runtime routing and route-attributed AI accounting, social relationships, Team invitation/lifecycle collaboration, workspace-owned Music resources, Knowledge, Profile Agent, HomeServer Agent continuity, Agent Radar, CRM, transcriptions, and Music/Studio capabilities are ready.');
                redirect(url('/admin/users.php'));
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

vp3_public_header('Database Upgrade — VP3', 'Upgrade the VP3 database and application capabilities.', ['compact' => true]);
?>
<main class="vp3-auth-shell">
  <section class="vp3-auth-visual">
    <div class="vp3-auth-visual-content">
      <div class="vp3-kicker">System maintenance</div>
      <h1>Keep VP3 capabilities current.</h1>
      <p>The upgrade process adds the current subscription, composable entitlement, plugin lifecycle, social, canonical human messaging, billing, AI, HomeServer, collaboration, Browser Companion device authentication + Browser Share backend + private rich media + Live Rooms/Cloak Mode + Source Change Intelligence + Claims + Moderation + Search & Discovery, scheduling, unified User Calendar, calendar sync, Team Scheduling, Appointment Lifecycle + Automation, Video Meetings + Meeting Intelligence + Meeting Agenda orchestration + Meeting Action execution + Follow-Through Intelligence + Meeting Outcome Learning + Adaptive Meeting Planning + Plan-to-Action Handoff + Follow-Through Verification & Closure + Cross-Meeting Continuity + Meeting Closure & Recurring Continuity + manual Calendar meetings, Paid Appointments, Agent Work Control + Dependencies, Objective Verification + Adaptive Replanning, Objective Memory + Outcome Learning, Goals + Strategy + Adaptive Roadmaps + Forecast Review Learning, analytics, CRM and Studio schema without replacing existing user content.</p>
    </div>
  </section>
  <section class="vp3-auth-form-side">
    <div class="vp3-auth-card">
      <div class="vp3-kicker">Database</div>
      <h1>VP3 Database Upgrade</h1>
      <?php if($upgradeLanding): ?>
        <div id="upgradeStatus" role="status">
          <p>Checking which database updates are needed…</p>
          <a href="?check=1">Open the full check</a>
        </div>
      <?php endif; ?>
      <?php if ($complete || $upgradeLanding): ?>
        <div id="upgradeReady" <?= $upgradeLanding?'hidden':'' ?>>
        <div class="vp3-alert success">The current VP3 schema is installed and ready.</div>
        <p class="vp3-auth-intro">Subscription packages, composable add-on entitlements, canonical opt-in plugins, social relationships, canonical human messaging, Browser Companion device authentication + Browser Share backend + private rich media + Live Rooms/Cloak Mode + Source Change Intelligence + Claims + Moderation + Search & Discovery, durable Agent history, Agent-scoped Brain memory, native Agent Scheduling, unified User Calendar, external calendar synchronization, round-robin and collective Team Scheduling, Appointment Lifecycle + Automation, Video Meetings + Meeting Intelligence + Meeting Agenda orchestration + Meeting Action execution + Follow-Through Intelligence + Meeting Outcome Learning + Adaptive Meeting Planning + Plan-to-Action Handoff + Follow-Through Verification & Closure + Cross-Meeting Continuity + Meeting Closure & Recurring Continuity + manual Calendar meetings, Commerce + Paid Scheduling, Agent Work Control + Dependencies, Objective Verification + Adaptive Replanning, Objective Memory + Outcome Learning, Goals + Strategy + Adaptive Roadmaps + Forecast Review Learning, canonical Agent runtime routing, Team invitation and membership lifecycle, workspace-owned Music resources, AI quota and route-attributed execution accounting, private Knowledge, Profile Agent, HomeServer Agent continuity, Agent Radar, CRM, voice identity, transcriptions and Music/Studio capabilities are available.</p>
        <a class="vp3-btn primary" href="<?= e(url('/admin/users.php')) ?>">Manage Users →</a>
        </div>
      <?php endif; ?>
      <?php if (!$complete): ?>
        <div id="upgradeNeeded" <?= $upgradeLanding?'hidden':'' ?>>
        <p class="vp3-auth-intro">Run the current schema upgrade while preserving existing content and access. Existing accounts, package assignments, team memberships, token balances, music content, plugin preferences, Agent identities, Agent-scoped Brain memories, schedules, canonical bookings, lifecycle history, intake answers, automation deliveries, commerce provider connections, products, orders, payment/refund lineage, calendar events, calendar connections, Team scheduling pools, video meeting records/invitations/transcripts/intelligence notes/objectives/agendas/action execution history/follow-through monitors/aggregate outcome-learning patterns/follow-through planning metadata/plan-to-action handoff snapshots/intended-outcome verification closures/cross-meeting continuity lineage/immutable meeting closure snapshots/next-meeting handoffs/access settings, durable Agent work controls/dependencies, objective verification history, learned objective patterns, durable goals, goal-objective strategy links, advisory goal roadmaps/milestones, goal forecast review snapshots and conversations are preserved, including Team membership history, legacy Team direct messages and existing add-on grants.</p>
        <?php if ($error): ?><div class="vp3-alert error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post">
          <?= csrf_field() ?>
          <button class="vp3-btn primary" type="submit">Run Upgrade →</button>
        </form>
        </div>
      <?php endif; ?>
      <?php if($upgradeLanding): ?>
        <script>
        (async()=>{
          const status=document.getElementById('upgradeStatus');
          const controller=new AbortController();
          const deadline=setTimeout(()=>controller.abort(),30000);
          try{
            const response=await fetch('?check=1',{credentials:'same-origin',cache:'no-store',redirect:'error',
              headers:{Accept:'application/json'},signal:controller.signal});
            if(!response.ok || !response.headers.get('Content-Type')?.startsWith('application/json'))throw Error();
            const {complete}=await response.json();
            if(typeof complete!=='boolean')throw Error();
            document.getElementById(complete?'upgradeReady':'upgradeNeeded').hidden=false;
            status.hidden=true;
          }catch{
            status.querySelector('p').textContent='The database check did not finish. No upgrade has started.';
          }finally{clearTimeout(deadline);}
        })();
        </script>
      <?php endif; ?>
    </div>
  </section>
</main>
<?php vp3_public_footer(); ?>
