<?php
declare(strict_types=1);
$GLOBALS['STONEFELLOW_BOOTSTRAP_STARTED'] = microtime(true);
require_once __DIR__.'/request-performance.php';
if(is_file(__DIR__.'/cloud-process-debug-v1.php')){
    require_once __DIR__.'/cloud-process-debug-v1.php';
    Vp3CloudProcessV1::begin();
}

if (!headers_sent()) {
    header('Permissions-Policy: microphone=(self), camera=(self), midi=(self)');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params(['httponly'=>true,'secure'=>$secure,'samesite'=>'Lax','path'=>'/']);
    if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('opening');
    $vp3OpenStart = hrtime(true);
    if (!session_start()) {
        require_once __DIR__.'/web-login-v1.php';
        vp3_web_diag_v1('session_unavailable');
        http_response_code(503);
        header('Retry-After: 3');
        header('Cache-Control: private, no-store');
        exit('VP3 session storage is temporarily unavailable. Please retry.');
    }
    if (method_exists('Vp3CloudProcessV1','duration')) Vp3CloudProcessV1::duration('session.open',$vp3OpenStart);
}

if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('session');
define('STONEFELLOW_ROOT', dirname(__DIR__));
$configFile=STONEFELLOW_ROOT.'/config.php';
$config=is_file($configFile)?require $configFile:[
    'db'=>['dsn'=>'','user'=>'','pass'=>''],
    'site'=>['name'=>'Stonefellow','email'=>'stonefellow74@gmail.com','base_path'=>'','send_contact_email'=>false],
    'uploads'=>['max_audio_bytes'=>25*1024*1024,'max_image_bytes'=>5*1024*1024,'max_stem_package_bytes'=>2*1024*1024*1024,'stem_chunk_bytes'=>8*1024*1024,'max_user_photo_bytes'=>25*1024*1024,'max_user_recording_bytes'=>512*1024*1024,'max_user_video_bytes'=>4*1024*1024*1024],
];

require_once __DIR__.'/functions.php';
require_once __DIR__.'/db.php';
require_once __DIR__.'/permissions.php';
require_once __DIR__.'/auth.php';
vp3_web_boot_v1();

// Keep database waits and feature loading outside the session lock for
// established background requests. First visits still persist their binding.
// Entitlement and request gates below apply to all reads.
$vp3SnapshotRead=function_exists('request_performance_snapshot_v1')
    && (request_performance_snapshot_v1() || request_performance_chat_history_read());
if($vp3SnapshotRead && session_status()===PHP_SESSION_ACTIVE){
    require_once __DIR__.'/permissions.php';
    require_once __DIR__.'/auth.php';
    if(!request_performance_account_snapshot_v1() && current_user()){
        csrf_token(); // Persist a first visit's page binding before releasing the lock.
        if(session_write_close() && class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('released');
    }
}

if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('identity');
require_once __DIR__.'/homeserver-vp3.php';
require_once __DIR__.'/homeserver-account-pairing-v1210.php';
require_once __DIR__.'/homeserver-https-relay-v1300.php';
require_once __DIR__.'/homeserver-agent-v018.php';
require_once __DIR__.'/homeserver-capabilities-v024.php';
require_once __DIR__.'/homeserver-capability-registry-v033.php';
require_once __DIR__.'/homeserver-scope-v026.php';
require_once __DIR__.'/homeserver-acceptance-v027.php';
require_once __DIR__.'/site-settings.php';
require_once __DIR__.'/agent-runtime-v125.php';
require_once __DIR__.'/agent-ops-v126.php';
if(!headers_sent())header('X-Stonefellow-Production: '.STONEFELLOW_PRODUCTION_V126);
require_once __DIR__.'/permissions.php';
require_once __DIR__.'/subscriptions.php';
require_once __DIR__.'/agent-specialist-management-v1.php';
require_once __DIR__.'/ai-usage-accounting-v032.php';
require_once __DIR__.'/agent-compute-v020.php';
require_once __DIR__.'/agent-compute-v021.php';
require_once __DIR__.'/agent-compute-v023.php';
require_once __DIR__.'/agent-runtime-routing-v420.php';
require_once __DIR__.'/agent-radar-foundation.php';
require_once __DIR__.'/agent-radar-native-profile.php';
require_once __DIR__.'/agent-radar-external.php';
require_once __DIR__.'/agent-radar-server.php';
require_once __DIR__.'/agent-radar-gateway.php';
require_once __DIR__.'/agent-radar-access-profiles.php';
require_once __DIR__.'/agent-access.php';
require_once __DIR__.'/agent-access-chat.php';
require_once __DIR__.'/agent-relationship-intelligence.php';
require_once __DIR__.'/agent-relationship-chat.php';
require_once __DIR__.'/agent-crm.php';
require_once __DIR__.'/agent-crm-chat.php';
require_once __DIR__.'/agent-operator-intelligence.php';
require_once __DIR__.'/agent-radar-chat.php';
require_once __DIR__.'/agent-radar-portal.php';
require_once __DIR__.'/vp3-analytics.php';
require_once __DIR__.'/agent-referral-attribution.php';
require_once __DIR__.'/profile-webmcp-analytics-v130.php';
require_once __DIR__.'/profile-webmcp-actions-v150.php';
require_once __DIR__.'/vp3-analytics-dashboard.php';
require_once __DIR__.'/vp3-analytics-intelligence.php';
require_once __DIR__.'/vp3-analytics-chat.php';
require_once __DIR__.'/agent-manifest.php';
require_once __DIR__.'/subscription-lifecycle.php';
require_once __DIR__.'/chat-settings-v237.php';
require_once __DIR__.'/permissions-v105.php';
require_once __DIR__.'/personal-capabilities-v242.php';
require_once __DIR__.'/plugin-registry-v320.php';
require_once __DIR__.'/user-agent-system-v236.php';
require_once __DIR__.'/agent-scheduling-v430.php';
require_once __DIR__.'/agent-calendar-sync-v500.php';
require_once __DIR__.'/agent-scheduling-public-v450.php';
require_once __DIR__.'/agent-scheduling-tools-v460.php';
require_once __DIR__.'/user-calendar-v1300.php';
require_once __DIR__.'/calendar-schedule-awareness-v1330.php';
require_once __DIR__.'/user-agent-lifecycle-v390.php';
require_once __DIR__.'/user-data-usage-v236.php';
require_once __DIR__.'/midi-v217.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/extension-device-auth-v2000.php';
require_once __DIR__.'/extension-device-token-v2100.php';
require_once __DIR__.'/subscription-request-gates.php';
require_once __DIR__.'/notifications.php';
require_once __DIR__.'/agent-reminders-v1.php';
require_once __DIR__.'/client-release-intelligence-v100.php';
require_once __DIR__.'/client-release-rollouts-v110.php';
require_once __DIR__.'/client-release-health-v120.php';
require_once __DIR__.'/client-release-incidents-v130.php';
require_once __DIR__.'/client-release-risk-v140.php';
require_once __DIR__.'/client-release-readiness-v150.php';
require_once __DIR__.'/client-fleet-maintenance-v160.php';
require_once __DIR__.'/client-release-automation-v170.php';
require_once __DIR__.'/client-release-command-center-v180.php';
require_once __DIR__.'/agent-chat-activity.php';
require_once __DIR__.'/artist-workspaces-v104.php';
require_once __DIR__.'/team-workspace-lifecycle-v350.php';
require_once __DIR__.'/agent-team-scheduling-v600.php';
require_once __DIR__.'/agent-team-scheduling-tools-v610.php';
require_once __DIR__.'/agent-appointment-lifecycle-v700.php';
require_once __DIR__.'/agent-commerce-v800.php';
require_once __DIR__.'/agent-paid-appointments-v800.php';
require_once __DIR__.'/profile-webmcp-commerce-v160.php';
require_once __DIR__.'/profile-webmcp-campaigns-v170.php';
require_once __DIR__.'/profile-webmcp-rewards-v180.php';
require_once __DIR__.'/team-subscription.php';
require_once __DIR__.'/social-network-v320.php';
require_once __DIR__.'/social-network-v321.php';
require_once __DIR__.'/human-messaging-v370.php';
require_once __DIR__.'/browser-share-v2010.php';
require_once __DIR__.'/browser-share-chat-feed-v2020.php';
require_once __DIR__.'/browser-share-media-v2040.php';
require_once __DIR__.'/browser-source-feed-v2050.php';
require_once __DIR__.'/research-projects-v2060.php';
require_once __DIR__.'/browser-capture-routing-r4.php';
require_once __DIR__.'/live-rooms-v2070.php';
require_once __DIR__.'/browser-trust-v2080.php';
require_once __DIR__.'/search-discovery-v2090.php';
require_once __DIR__.'/music-workspace-plugin-v320.php';
require_once __DIR__.'/plugin-lifecycle-v360.php';
require_once __DIR__.'/connected-sites-v100.php';
require_once __DIR__.'/artist-workspace-v181.php';
require_once __DIR__.'/music-workspace-release-schema-v330.php';
require_once __DIR__.'/music-workspace-resources-v330.php';
require_once __DIR__.'/music-workspace-resources-v331.php';
require_once __DIR__.'/artist-media-v182.php';
require_once __DIR__.'/artist-posts-v183.php';
require_once __DIR__.'/artist-shows-v184.php';
require_once __DIR__.'/artist-music-v185.php';
require_once __DIR__.'/music-song-metadata-v1.php';
require_once __DIR__.'/music-listening-v1.php';
require_once __DIR__.'/music-provider-v1.php';
require_once __DIR__.'/artist-admin-routing-v185.php';
require_once __DIR__.'/release-agent-v105.php';
require_once __DIR__.'/release-workspace-v332.php';
require_once __DIR__.'/agent-integrations-v105.php';
require_once __DIR__.'/release-guard-v105.php';
require_once __DIR__.'/knowledge.php';
require_once __DIR__.'/shared-knowledge-index-v236.php';
require_once __DIR__.'/recommendations.php';
require_once __DIR__.'/player-v76.php';
require_once __DIR__.'/stems-v30.php';
require_once __DIR__.'/agent-memory-scope-v410.php';
require_once __DIR__.'/agent-brain-v82.php';
require_once __DIR__.'/agent-brain-v122.php';
require_once __DIR__.'/agent-brain-runtime-v125.php';
require_once __DIR__.'/agent-memory-lifecycle-v123.php';
require_once __DIR__.'/agent-task-lifecycle-v123.php';
require_once __DIR__.'/agent-brain-context-v142.php';
require_once __DIR__.'/agent-proactive-v93.php';
require_once __DIR__.'/agent-action-system-v124.php';
require_once __DIR__.'/agent-learning-history-v317.php';
require_once __DIR__.'/agent-task-outcome-closure-v314.php';
require_once __DIR__.'/agent-radar-conversion-outcome-v315.php';
require_once __DIR__.'/agent-proactive-v123.php';
require_once __DIR__.'/release-proactive-v105.php';
require_once __DIR__.'/agent-proactive-rescore-v123.php';
require_once __DIR__.'/agent-activity-v94.php';
require_once __DIR__.'/agent-chat-continuity-v101.php';
require_once __DIR__.'/agent-event-infrastructure-v1920.php';
require_once __DIR__.'/cognitive-domain-manifest-v2370.php';
require_once __DIR__.'/cognitive-live-session-v2370.php';
require_once __DIR__.'/crm-v180.php';
require_once __DIR__.'/agent-ecosystem-v118.php';
require_once __DIR__.'/agent-proactive-operations-v036.php';
require_once __DIR__.'/cognitive-runtime-v500.php';
require_once __DIR__.'/cognitive-runtime-meetings-v500.php';
require_once __DIR__.'/cognitive-runtime-session-v2370.php';
require_once __DIR__.'/cognitive-cards-v520.php';
require_once __DIR__.'/cognitive-domain-integration-v2380.php';
require_once __DIR__.'/cognitive-domain-integration-v2390.php';
require_once __DIR__.'/homeserver-federated-data-v240.php';
require_once __DIR__.'/homeserver-reconciliation-v246.php';
require_once __DIR__.'/homeserver-contacts-v241.php';
require_once __DIR__.'/homeserver-knowledge-v242.php';
require_once __DIR__.'/homeserver-tasks-calendar-v243.php';
require_once __DIR__.'/homeserver-files-v244.php';
require_once __DIR__.'/homeserver-agent-brain-memory-v245.php';
require_once __DIR__.'/tracky-cloud-v270.php';
require_once __DIR__.'/homeserver-shared-agent-v210.php';
require_once __DIR__.'/homeserver-execution-routing-v220.php';
require_once __DIR__.'/homeserver-local-execution-v230.php';
require_once __DIR__.'/homeserver-local-reads-v231.php';
require_once __DIR__.'/homeserver-compute-v232.php';
require_once __DIR__.'/homeserver-governed-actions-v233.php';
require_once __DIR__.'/homeserver-voice-v234.php';
require_once __DIR__.'/homeserver-profile-agent-v235.php';
require_once __DIR__.'/homeserver-acceptance-v236.php';
require_once __DIR__.'/homeserver-acceptance-v247.php';
require_once __DIR__.'/homeserver-agent-read-v230.php';
require_once __DIR__.'/cognitive-learning-v540.php';
require_once __DIR__.'/cognitive-planning-v550.php';
require_once __DIR__.'/cognitive-orchestration-v560.php';
require_once __DIR__.'/cognitive-memory-v570.php';
require_once __DIR__.'/cognitive-memory-promotion-v2400.php';
require_once __DIR__.'/cognitive-attention-v2410.php';
require_once __DIR__.'/cognitive-context-v2420.php';
require_once __DIR__.'/cognitive-continuity-v2440.php';
require_once __DIR__.'/cognitive-turn-v2430.php';
require_once __DIR__.'/cognitive-followthrough-v2450.php';
require_once __DIR__.'/cognitive-supervision-v2460.php';
require_once __DIR__.'/cognitive-autonomy-v2470.php';
require_once __DIR__.'/cognitive-portfolio-v2480.php';
require_once __DIR__.'/cognitive-forecast-v2490.php';
require_once __DIR__.'/cognitive-optimization-v2510.php';
require_once __DIR__.'/cognitive-resource-budget-v2520.php';
require_once __DIR__.'/cognitive-replanning-v2530.php';
require_once __DIR__.'/cognitive-commitment-protection-v2540.php';
require_once __DIR__.'/cognitive-economics-v2550.php';
require_once __DIR__.'/cognitive-budget-governance-v2560.php';
require_once __DIR__.'/cognitive-value-roi-v2570.php';
require_once __DIR__.'/cognitive-decision-calibration-v2580.php';
require_once __DIR__.'/cognitive-current-state-v2590.php';
require_once __DIR__.'/cognitive-presentation-firewall-v2590.php';
require_once __DIR__.'/cognitive-domain-registry-v2600.php';
require_once __DIR__.'/campaigns-rewards-v100.php';
require_once __DIR__.'/campaigns-rewards-types-v118.php';
require_once __DIR__.'/campaigns-rewards-platform-v100.php';
require_once __DIR__.'/campaigns-rewards-schema-v123.php';
require_once __DIR__.'/campaigns-rewards-schema-v124.php';
require_once __DIR__.'/campaigns-rewards-schema-v125.php';
require_once __DIR__.'/campaigns-rewards-schema-v126.php';
require_once __DIR__.'/campaigns-rewards-domain-v100.php';
require_once __DIR__.'/campaigns-rewards-v110.php';
require_once __DIR__.'/campaigns-rewards-v118.php';
require_once __DIR__.'/campaigns-rewards-v119.php';
require_once __DIR__.'/campaigns-rewards-v120.php';
require_once __DIR__.'/campaigns-rewards-v121.php';
require_once __DIR__.'/campaigns-rewards-v122.php';
require_once __DIR__.'/campaigns-rewards-v123.php';
require_once __DIR__.'/campaigns-rewards-v124.php';
require_once __DIR__.'/campaigns-rewards-v125.php';
require_once __DIR__.'/campaigns-rewards-v126.php';
require_once __DIR__.'/cognitive-entity-graph-v2610.php';
require_once __DIR__.'/cognitive-operations-v2300.php';
require_once __DIR__.'/cognitive-priority-queue-v2310.php';
require_once __DIR__.'/cognitive-opportunities-v2320.php';
require_once __DIR__.'/cognitive-action-planning-v2330.php';
require_once __DIR__.'/cognitive-calibration-v2350.php';
// These release manifest helpers are used by release tools only. Avoid
// opening them on Chat document and saved-history reads. All request,
// subscription, identity and permission gates still execute below.
if (!(($_SERVER['REQUEST_METHOD']??'')==='GET'&&realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===STONEFELLOW_ROOT.'/chat.php')
    && !request_performance_chat_history_read()) {
require_once __DIR__.'/cognitive-release-v2360.php';
require_once __DIR__.'/cognitive-release-v2370.php';
require_once __DIR__.'/cognitive-release-v2380.php';
require_once __DIR__.'/cognitive-release-v2390.php';
require_once __DIR__.'/cognitive-release-v2400.php';
require_once __DIR__.'/cognitive-release-v2410.php';
require_once __DIR__.'/cognitive-release-v2420.php';
require_once __DIR__.'/cognitive-release-v2430.php';
require_once __DIR__.'/cognitive-release-v2440.php';
require_once __DIR__.'/cognitive-release-v2450.php';
require_once __DIR__.'/cognitive-release-v2460.php';
require_once __DIR__.'/cognitive-release-v2470.php';
require_once __DIR__.'/cognitive-release-v2480.php';
require_once __DIR__.'/cognitive-release-v2490.php';
require_once __DIR__.'/cognitive-release-v2510.php';
require_once __DIR__.'/cognitive-release-v2520.php';
require_once __DIR__.'/cognitive-release-v2530.php';
require_once __DIR__.'/cognitive-release-v2540.php';
require_once __DIR__.'/cognitive-release-v2550.php';
require_once __DIR__.'/cognitive-release-v2560.php';
require_once __DIR__.'/cognitive-release-v2570.php';
require_once __DIR__.'/cognitive-release-v2580.php';
require_once __DIR__.'/cognitive-release-v2590.php';
require_once __DIR__.'/cognitive-release-v2600.php';
require_once __DIR__.'/campaigns-rewards-release-v100.php';
require_once __DIR__.'/campaigns-rewards-release-v110.php';
require_once __DIR__.'/campaigns-rewards-release-v118.php';
require_once __DIR__.'/campaigns-rewards-release-v119.php';
require_once __DIR__.'/campaigns-rewards-release-v120.php';
require_once __DIR__.'/campaigns-rewards-release-v121.php';
require_once __DIR__.'/campaigns-rewards-release-v122.php';
require_once __DIR__.'/campaigns-rewards-release-v123.php';
require_once __DIR__.'/campaigns-rewards-release-v124.php';
require_once __DIR__.'/campaigns-rewards-release-v125.php';
require_once __DIR__.'/campaigns-rewards-release-v126.php';
require_once __DIR__.'/cognitive-release-v2610.php';
}
require_once __DIR__.'/cognitive-proactive-now-v2340.php';
require_once __DIR__.'/cognitive-feed-v530.php';
require_once __DIR__.'/cognitive-presentation-v510.php';
require_once __DIR__.'/agent-cognitive-loop-v310.php';
require_once __DIR__.'/agent-surface-context-v131.php';
require_once __DIR__.'/media-studio-v86.php';
require_once __DIR__.'/agent-tools-v84.php';
require_once __DIR__.'/agent-capability-awareness-v1.php';
require_once __DIR__.'/agent-capability-chat-v1.php';
require_once __DIR__.'/ai-settings.php';
require_once __DIR__.'/user-llm-v1.php';
require_once __DIR__.'/system-apps-v100.php';
require_once __DIR__.'/system-apps-v110.php';
require_once __DIR__.'/system-apps-v120.php';
require_once __DIR__.'/system-apps-v130.php';
require_once __DIR__.'/system-apps-v140.php';
require_once __DIR__.'/system-apps-v150.php';
require_once __DIR__.'/system-apps-v160.php';
require_once __DIR__.'/system-apps-v170.php';
require_once __DIR__.'/system-apps-v180.php';
require_once __DIR__.'/system-apps-v190.php';
require_once __DIR__.'/system-apps-v200.php';
require_once __DIR__.'/system-apps-v210.php';
require_once __DIR__.'/system-apps-v220.php';
require_once __DIR__.'/system-apps-v230.php';
require_once __DIR__.'/system-apps-v240.php';
require_once __DIR__.'/system-apps-v250.php';
require_once __DIR__.'/system-apps-v260.php';
require_once __DIR__.'/system-apps-v270.php';
require_once __DIR__.'/system-apps-v280.php';
require_once __DIR__.'/system-apps-v290.php';
require_once __DIR__.'/system-apps-v300.php';
require_once __DIR__.'/system-apps-v310.php';
require_once __DIR__.'/system-apps-v320.php';
require_once __DIR__.'/system-apps-v330.php';
require_once __DIR__.'/cloud-hosting-v100.php';
require_once __DIR__.'/cloud-hosting-v110.php';
require_once __DIR__.'/cloud-hosting-v120.php';
require_once __DIR__.'/cloud-hosting-ui-v140.php';
require_once __DIR__.'/cloud-hosting-release-v150.php';
require_once __DIR__.'/cloud-hosting-domains-v200.php';
require_once __DIR__.'/cloud-hosting-releases-v220.php';
require_once __DIR__.'/cloud-hosting-diagnostics-v230.php';
require_once __DIR__.'/cloud-hosting-health-v240.php';
require_once __DIR__.'/cloud-hosting-agent-v130.php';
require_once __DIR__.'/ai-runtime-v100.php';
require_once __DIR__.'/agent-tools-v90.php';
require_once __DIR__.'/agent-tools-v91.php';
require_once __DIR__.'/chat-engine.php';
require_once __DIR__.'/chat-agent-policy-v236.php';
require_once __DIR__.'/profile-agent.php';
require_once __DIR__.'/profile-agent-boundary-v390.php';
require_once __DIR__.'/profile-visitor-crm-v243.php';
require_once __DIR__.'/profile-agent-runtime.php';
require_once __DIR__.'/profile-visitor-speech-pa4a.php';
require_once __DIR__.'/profile-attention-pa4b.php';
require_once __DIR__.'/profile-event-projection-pa4b.php';
require_once __DIR__.'/profile-conversion-outcomes-v179.php';
require_once __DIR__.'/agent-visual-onboarding-v120.php';
require_once __DIR__.'/agent-onboarding-skill-v100.php';
require_once __DIR__.'/chat-onboarding-v241.php';
require_once __DIR__.'/member-navigation.php';
require_once __DIR__.'/release-chat-v105.php';
require_once __DIR__.'/phone-workspace-v1.php';
require_once __DIR__.'/phone-browser-v1.php';
require_once __DIR__.'/phone-workspace-ui-v1.php';
require_once __DIR__.'/phone-recording-pipeline-v1.php';
require_once __DIR__.'/profile-phone-v1.php';

// Usage reports and package-pricing requests use persisted state. A server-owned entry point may
// suppress request maintenance without suppressing any authentication or access
// gate. Request parameters never select this mode.
$specialistUsageReadOnly = defined('VP3_SPECIALIST_USAGE_READ_ONLY')
    && VP3_SPECIALIST_USAGE_READ_ONLY === true;
$specialistPricingRequest = defined('VP3_SPECIALIST_PRICING_REQUEST')
    && VP3_SPECIALIST_PRICING_REQUEST === true;
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('features');
if (!$specialistUsageReadOnly && !$specialistPricingRequest) {
subscription_lifecycle_boot();
artist_workspace_v104_boot_contextual_roles();
}
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('account');
subscription_request_gate();
permission_v105_enforce_request_gates();
artist_admin_routing_v185_apply();
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('gates');
if (!$specialistUsageReadOnly && !$specialistPricingRequest) {
agent_runtime_v125_boot();
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('runtime');
if (!$vp3SnapshotRead && !request_performance_media_read() && !request_performance_chat_history_read() && !request_performance_phone_state_read() && !request_performance_interactive_agent_request()) {
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('maintenance_begin');
agent_runtime_v126_housekeeping_maybe();
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('runtime_jobs');
if (request_performance_appointment_housekeeping()) agent_appointment_lifecycle_housekeeping_maybe_v700();
agent_commerce_housekeeping_maybe_v800();
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('commerce');
vp3_agent_referral_request_boot();
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('referrals');
agent_cognitive_loop_v310_boot();
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('cognition');
agent_task_outcome_v314_boot();
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('outcomes');
agent_radar_outcome_v315_boot();
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('radar');
}
}
if (!headers_sent()) header('Server-Timing: bootstrap;dur='.number_format((microtime(true)-$GLOBALS['STONEFELLOW_BOOTSTRAP_STARTED'])*1000, 2, '.', ''));

if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('bootstrap');
