<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once __DIR__.'/includes/annotated-onboarding-v1.php';
require_once __DIR__.'/includes/annotated-limits-v1.php';
require_once __DIR__.'/includes/hardware-builds-v1.php';
require_once __DIR__.'/includes/hardware-store-payments-v1.php';
require_once __DIR__.'/includes/hardware-owned-v1.php';
require_once __DIR__.'/includes/music-chat-library-v1.php';
require_once __DIR__.'/includes/music-preferences-v1.php';
require_once __DIR__.'/includes/music-session-v1.php';
require_once __DIR__.'/includes/agent-media-research-v1.php';
require_once __DIR__.'/includes/music-performance-v1.php';
require_once __DIR__.'/includes/music-catalog-review-v1.php';
require_once __DIR__.'/includes/music-intake-v1.php';
require_once __DIR__.'/includes/music-stem-recovery-v1.php';
require_once __DIR__.'/includes/stem-soundbase-schema.php';
require_once __DIR__.'/includes/agent-operator-owner-phone-v1.php';
require_once __DIR__ . '/includes/phone-tracking-v1.php';
require_once __DIR__ . '/includes/phone-tracking-chat-v1.php';
require_once __DIR__ . '/includes/homeserver-account-pairing-v1210.php';
require_once __DIR__ . '/includes/homeserver-scheduling-connector-v620.php';
require_once __DIR__ . '/includes/homeserver-commerce-agent-v1000.php';
require_once __DIR__ . '/includes/homeserver-https-relay-v1300.php';
require_once __DIR__ . '/includes/homeserver-shared-agent-v210.php';
require_once __DIR__ . '/includes/profile-event-clock-v1.php';
require_once __DIR__ . '/includes/profile-agent-handoff-pa3.php';
require_once __DIR__ . '/includes/profile-agent-knowledge-v1.php';
require_once __DIR__ . '/includes/profile-browser-phone-schema-v1.php';
require_once __DIR__ . '/includes/profile-browser-voice-schema-v1.php';
require_once __DIR__ . '/includes/profile-response-followthrough-v1.php';
require_once __DIR__ . '/includes/profile-visitor-replies-v1.php';
require_once __DIR__ . '/includes/profile-visitor-replies-crm-v1.php';
require_once __DIR__ . '/includes/profile-reply-followthrough-schema-v1.php';
require_once __DIR__ . '/includes/profile-image-catalog-v1.php';
require_once __DIR__ . '/includes/profile-image-edit-v1.php';
require_once __DIR__ . '/includes/profile-owner-drafts-v1.php';
require_once __DIR__ . '/includes/profile-calls-pa3c.php';
require_once __DIR__ . '/includes/profile-call-activity-pa3c.php';
require_once __DIR__ . '/includes/profile-visitor-speech-pa4a.php';
require_once __DIR__ . '/includes/profile-visit-music-v1.php';
require_once __DIR__ . '/includes/profile-attention-pa4b.php';
require_once __DIR__ . '/includes/profile-event-projection-pa4b.php';
require_once __DIR__ . '/includes/profile-conversation-checkout-pa5.php';
require_once __DIR__ . '/includes/agent-job-engine-v1900.php';
require_once __DIR__ . '/includes/agent-work-control-v173.php';
require_once __DIR__ . '/includes/agent-chat-read-v1.php';
require_once __DIR__ . '/includes/agent-connections-v1.php';
require_once __DIR__ . '/includes/agent-development-v1.php';
require_once __DIR__ . '/includes/agent-connection-health-v1.php';
require_once __DIR__ . '/includes/agent-connection-youtube-consent-v1.php';
require_once __DIR__ . '/includes/agent-connection-youtube-playback-v1.php';
require_once __DIR__ . '/includes/phone-sms-outbound-v120.php';
require_once __DIR__ . '/includes/phone-voice-conversation-v140.php';
require_once __DIR__ . '/includes/phone-voice-stream-v150.php';
require_once __DIR__ . '/includes/phone-worker-health-v171.php';

$pdo = db();
if (!$pdo) {
    http_response_code(500);
    exit('Database connection failed. Create config.php first and verify your database credentials.');
}

$error = '';
$complete = false;
$alreadyConfigured = false;

try {
    $schema = file_get_contents(__DIR__ . '/schema.sql');
    if ($schema === false) throw new RuntimeException('Could not read schema.sql.');
    $statements = array_filter(array_map('trim', preg_split('/;\s*(?:\R|$)/', $schema) ?: []));
    foreach ($statements as $sql) if ($sql !== '') $pdo->exec($sql);
    // Profile speech and live owner controls use the canonical Chat preferences.
    chat_settings_ensure_schema_v237($pdo);

    ensure_access_schema();
    subscription_ensure_schema($pdo);
    subscription_entitlements_v340_ensure_schema($pdo);
    vp3_specialist_management_ensure_schema_v1($pdo);
    ai_usage_accounting_v032_ensure_schema($pdo);
    vp3_user_llm_v1_schema($pdo);
    // schema.sql is the historical install baseline. Normalize it immediately to
    // the current architecture so fresh installs never retain retired constraints
    // or mixed workspace ownership/lifecycle state.
    artist_workspace_v104_ensure_schema();
    workspace_team_v350_ensure_schema($pdo);
    vp3_plugin_ensure_schema_v320($pdo);
    tracky_cloud_v270_ensure_schema($pdo);
    vp3_connected_sites_ensure_schema_v100($pdo);
    require_once __DIR__.'/includes/fitness-reports-v1.php';
    vp3_fit_install_v1($pdo);
    crm_v180_ensure_schema($pdo);
    campaigns_rewards_platform_ensure_schema_v100($pdo);
    vp3_profile_visitor_replies_crm_install_v1($pdo);
    vp3_phone_caller_contacts_ensure_schema_v1($pdo);
    campaigns_rewards_ensure_schema_v100($pdo);
    campaigns_rewards_journey_release_ensure_schema_v123($pdo);
    campaigns_rewards_journey_operations_ensure_schema_v124($pdo);
    campaigns_rewards_decision_ensure_schema_v125($pdo);
    campaigns_rewards_optimization_ensure_schema_v126($pdo);
    vp3_social_ensure_schema_v320($pdo);
    vp3_human_messaging_v370_ensure_schema($pdo);
    artist_workspace_v181_ensure_schema($pdo);
    vp3_plugin_migrate_legacy_v360($pdo);
    vp3_human_messaging_v370_migrate_legacy($pdo);
    // A new site needs the same browser, research and search tables as an upgrade.
    vp3_extension_device_token_ensure_schema_v2100($pdo);
    vp3_browser_share_ensure_schema_v2010($pdo);
    vp3_browser_share_media_ensure_schema_v2040($pdo);
    if (!vp3_browser_source_feed_schema_ready_v2050($pdo)) vp3_browser_source_feed_ensure_schema_v2050($pdo);
    vp3_research_ensure_schema_v2060($pdo);
    vp3_live_room_ensure_schema_v2070($pdo);
    vp3_browser_trust_ensure_schema_v2080($pdo);
    vp3_search_ensure_schema_v2090($pdo);
    vp3_annotated_onboarding_install_v1($pdo);
    vp3_annotated_limits_install_v1($pdo);
    music_workspace_release_schema_v330_ensure($pdo);
    music_workspace_resources_v330_ensure_schema($pdo);
    artist_media_v182_ensure_schema($pdo);
    artist_music_v185_ensure_schema($pdo);
    music_song_metadata_v1_install($pdo);
    music_listening_v1_install($pdo);
    music_provider_v1_install($pdo);
    password_reset_ensure_schema();
    user_agent_system_ensure_schema_v236($pdo);
    vp3_phone_ensure_schema_v100($pdo);
    vp3_phone_sms_ensure_schema_v110($pdo);
    vp3_phone_sms_outbound_ensure_schema_v120($pdo);
    vp3_phone_voice_ensure_schema_v130($pdo);
    vp3_phone_voice_ensure_v140($pdo);
    vp3_phone_stream_ensure_v150($pdo);
    vp3_phone_worker_health_ensure_v171($pdo);
    vp3_phone_workspace_ensure_schema_v1($pdo);
    require_once __DIR__.'/includes/specialist-training-first-list-v1.php';
    vp3_training_first_list_install_v1($pdo);
    require_once __DIR__.'/includes/specialist-training-calendar-v1.php';
    vp3_training_calendar_install_v1($pdo);
    vp3_phone_recording_ensure_schema_v1($pdo);
    vp3_operator_auto_call_ensure_schema_v1($pdo);
    vp3_operator_live_ensure_schema_v1($pdo);
    VP3OperatorOwnerPhoneV1::install($pdo);
    vp3_profile_phone_install_v1($pdo);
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
    music_stem_recovery_schema_v1($pdo);
    stem_soundbase_install($pdo);
    reminder_schema_v1($pdo);
    profile_agent_ensure_schema($pdo);
    vp3_profile_responses_install_v1($pdo);
    vp3_profile_knowledge_install_v1($pdo);
    vp3_profile_browser_phone_install_v1($pdo);
    vp3_profile_browser_voice_install_v1($pdo);
    vp3_profile_response_followthrough_install_v1($pdo);
    vp3_profile_visitor_replies_install_v1($pdo);
    vp3_profile_reply_followthrough_install_v1($pdo);
    vp3_profile_event_clock_install_v1($pdo);
    agent_job_engine_ensure_schema_v1900($pdo);
    agent_work_control_ensure_schema_v173($pdo);
    vp3_profile_handoff_ensure_schema_pa3($pdo);
    vp3_profile_image_catalog_install_v1($pdo);
    vp3_profile_image_edit_install_v1($pdo);
    vp3_hardware_builds_install_v1($pdo);
    vp3_hardware_store_install_v1($pdo);
    vp3_hardware_store_payment_install_v1($pdo);
    vp3_hardware_owned_install_v1($pdo);
    vp3_profile_owner_drafts_ensure_schema_v1($pdo);
    vp3_phone_schema_v1($pdo);
    vp3_phone_chat_schema_v1($pdo);
    require_once __DIR__.'/includes/video-export-v1.php';
    vp3_video_export_install_v1($pdo);
    vp3_profile_call_ensure_schema_pa3c($pdo);
    vp3_profile_call_activity_ensure_schema_pa3c($pdo);
    vp3_profile_speech_ensure_schema_pa4a($pdo);
    vp3_profile_visit_music_install_v1($pdo);
    vp3_profile_attention_ensure_schema_pa4b($pdo);
    vp3_profile_projection_ensure_schema_pa4b($pdo);
    agent_commerce_ensure_schema_v800($pdo);
    vp3_profile_checkout_ensure_schema_pa5($pdo);
    vp3_user_agent_lifecycle_ensure_schema_v390($pdo);
    vp3_agent_memory_scope_ensure_schema_v410($pdo);
    agent_event_ensure_schema_v1920($pdo);
    vp3_live_session_ensure_schema_v2370($pdo);
    // Fresh installs need the same core Chat foundation as upgrade.php.
    // Planning precedes orchestration because its durable runs reference plans.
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
    homeserver_shared_v210_ensure_schema($pdo);
    homeserver_federated_v240_ensure_schema($pdo);
    homeserver_reconciliation_v246_ensure_schema($pdo);
    homeserver_contacts_v241_ensure_schema($pdo);
    homeserver_execution_v230_ensure_schema($pdo);

    $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($count > 0) {
        $alreadyConfigured = true;
        $complete = true;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf()) throw new RuntimeException('Session expired. Please try again.');
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $displayName = trim((string)($_POST['display_name'] ?? 'VP3 Admin'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid admin email.');
        if (strlen($password) < 12) throw new RuntimeException('Use an admin password with at least 12 characters.');

        $stmt = $pdo->prepare('INSERT INTO users (email,password_hash,display_name,role) VALUES (?,?,?,?)');
        $stmt->execute([$email,password_hash($password,PASSWORD_DEFAULT),$displayName,'admin']);

        $defaults = [
            'tagline' => 'Music. Stories. Connection.',
            'bio_subhead' => 'Rock, Americana and acoustic storytelling with a raw, close-to-the-room sound.',
            'genre' => 'Rock / Americana / Acoustic',
            'focus' => 'Original songs & studio sessions',
            'contact_email' => (string)site_config('email', 'stonefellow74@gmail.com'),
            'artist_bio' => default_bio(),
            'player_description' => 'A dark, intimate player for Stonefellow songs, acoustic sessions and new releases.',
            'link_spotify' => 'https://open.spotify.com/artist/4cngj2wPSfLjyibLMUpQFI',
            'link_apple_music' => 'https://music.apple.com/us/artist/stonefellow/1588143974',
            'link_tidal' => 'https://tidal.com/artist/28653042',
            'link_youtube' => 'https://www.youtube.com/@stonefellow',
            'link_instagram' => 'https://www.instagram.com/stonefellow',
            'link_facebook' => 'https://www.facebook.com/stonefellow',
        ];
        foreach ($defaults as $settingKey => $value) save_setting($settingKey, $value);

        $trackCount = (int)$pdo->query('SELECT COUNT(*) FROM tracks')->fetchColumn();
        if ($trackCount === 0) {
            $stmt = $pdo->prepare('INSERT INTO tracks (title,album,duration,lyrics,description,genre,mood,energy,tempo_bpm,keywords,audio_path,cover_path,sort_order,is_published,visibility) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)');
            foreach (fallback_tracks() as $order => $track) {
                $stmt->execute([$track['title'],$track['album'],$track['duration'],'',$track['description']??'',$track['genre']??'',$track['mood']??'',$track['energy']??'',$track['tempo_bpm']??null,$track['keywords']??'',$track['audio_path'],$track['cover_path'],$order+1,$track['visibility']??'public']);
            }
        }
        require_once __DIR__.'/includes/github-release-installation-v1.php';
        vp3_github_release_upgrade_receipt_v1($pdo,__DIR__);
        $complete = true;
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

if ($complete) {
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 Setup</title>';
    echo '<style>body{font-family:Inter,Arial,sans-serif;background:#f5f8fb;color:#07101f;padding:40px 20px;max-width:720px;margin:auto}main{background:#fff;border:1px solid #dfe6ee;border-radius:18px;padding:30px}a{color:#07101f;font-weight:700}</style><main>';
    if ($alreadyConfigured) echo '<h1>VP3 is already configured</h1><p>An administrator account already exists, so setup is locked.</p>';
    else echo '<h1>VP3 setup complete</h1><p>The database schema exists and the administrator account has been created.</p>';
    echo '<p><strong>Delete or rename setup.php now.</strong></p><p><a href="' . e(url('/login.php')) . '">Go to sign in →</a></p></main>';
    exit;
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 Setup</title><style>body{font-family:Inter,Arial,sans-serif;background:linear-gradient(180deg,#eef5fa,#fff);color:#07101f;margin:0;padding:60px 20px}main{max-width:620px;margin:auto;background:#fff;border:1px solid #dfe6ee;padding:30px;border-radius:18px;box-shadow:0 30px 80px rgba(31,48,72,.1)}label{display:block;margin:16px 0 6px;font-weight:700;font-size:13px}input{width:100%;padding:13px;box-sizing:border-box;background:#fff;color:#07101f;border:1px solid #ccd6e1;border-radius:10px}button{margin-top:20px;padding:13px 18px;background:#07101f;color:#fff;border:0;border-radius:999px;font-weight:bold;cursor:pointer}.error{color:#a74840}.note{color:#66758b;line-height:1.55}</style></head><body><main><h1>VP3 Setup</h1><p class="note">Create the first administrator account. Setup automatically locks after the first administrator is created.</p><?php if($error):?><p class="error"><?=e($error)?></p><?php endif;?><form method="post"><?=csrf_field()?><label for="display_name">Display Name</label><input id="display_name" name="display_name" value="VP3 Admin" required><label for="email">Admin Email</label><input id="email" name="email" type="email" required><label for="password">Admin Password (12+ characters)</label><input id="password" name="password" type="password" minlength="12" required><button type="submit">Create Admin</button></form></main></body></html>
