<?php
declare(strict_types=1);

// Resolve the destination before the legacy shell, composer or media scripts
// can run. A failed private load must never fall through to ordinary Chat.
if (isset($_SERVER['HTTP_X_VP3_CHAT_STORAGE']) ||
    array_intersect(['chat_storage','storage_destination','home_storage','private_home'],array_keys($_GET+$_POST))) {
    header('Cache-Control: private, no-store');
    if (($_SERVER['REQUEST_METHOD']??'')!=='GET' || $_GET!==['chat_storage'=>'home']
        || isset($_SERVER['HTTP_X_VP3_CHAT_STORAGE'])) {
        http_response_code(400); exit('Invalid Chat destination.');
    }
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
    require __DIR__.'/includes/bootstrap.php';
    require_once __DIR__.'/includes/participant-updates-v1.php';
    require_once __DIR__.'/includes/chat-home-r7.php';
    $owner=current_user();
    if (!$owner || !has_permission('chat.access',$owner) || !has_permission('account.access',$owner)
        || vp3_participant_scope_v1()!==null) {
        http_response_code(403); exit('Open Main Feed as its owner.');
    }
    try {
        $projection=vp3_home_feed_r7(db(), (int)$owner['id']);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        vp3_home_draft_r7($projection,url('/chat.php'));
    } catch (Throwable) {
        http_response_code(503); exit('Private draft unavailable. Verify your Main Feed and try again.');
    }
}

$chatRequestStarted = hrtime(true);
$chatPhpEntry = microtime(true);
// Keep the original destination before legacy selection or return-token routing can rewrite GET.
$profileAnalyticsOriginalQuery = (string)($_SERVER['QUERY_STRING'] ?? '');
$marketingFollowthroughOriginalQuery = $profileAnalyticsOriginalQuery;

$runtimeBuild = 'conversation-integration-v131-20260826';
$controlBuild = 'voice-learning-v1-20261101';
$controlBuild .= '-vrss-outcome-cards-s8b-20261103';
$controlBuild .= '-profile-doorbell-pa3-20261103';
$controlBuild .= '-profile-direct-calls-pa3c-20261104';
$chatScriptVersion = substr(hash_file('sha256', __DIR__.'/chat.js'),0,16);
$chatStyleVersion = substr(hash_file('sha256', __DIR__.'/chat.css'),0,16);
$controlBuild .= '-profile-attention-pa4b-' . substr($chatScriptVersion,0,12);
$controlBuild .= '-style-' . substr($chatStyleVersion,0,12);
$controlBuild .= '-canvas-image-generation-v1-listening-continuation-v1-live-player-history-v1-audio-debug-v1-recognition-reliability-v1-participant-conversation-v2-20261102-participant-updates-20261102-navigation-routing-20261101-task-notes-20261101-screen-v1353-reminders-v1354-longfellow-r3-transcripts-s3';
$controlBuild .= '-eyes-cross-tab-v1';
$controlBuild .= '-connected-sites-v1-initiative-workbench-v1';
$premiumVoiceBuild = 'premium-voice-agent-routing-v244-20260922-provider-audit1' . '-voice-v1351';
$voiceAssetBuild = 'chat-voice-proactive-v244-20260922' . '-voice-v1351-speech-recovery-20261031-mic-startup-20261101';
$voiceCacheBuild = 'chat-voice-proactive-v244-20260922-response-relevance-20261023-composer-r3' . '-voice-v1351';
$voiceCacheBuild .= '-eyes-v1344-speech-recovery-20261031-mic-startup-20261101';
$voiceCacheBuild .= '-learn-my-voice-v1-quiet-abort-20261102-eyes-cross-tab-v1';
$voiceCacheBuild .= '-eyes-named-setups-v1';
$voiceCacheBuild .= '-quiet-chat-startup';
$premiumVoiceBuild .= '-' . substr(hash_file('sha256', __DIR__ . '/premium-voice-v117.js'),0,12);
$voiceCacheBuild .= '-' . substr(hash_file('sha256', __DIR__ . '/chat-voice.js'), 0, 12);
$recordingUiBuild = 'chat-recording-results-v206-20260901-'.substr(hash_file('sha256',__DIR__.'/artist-listening-recordings.js'),0,12);
$recordingPersistenceBuild = 'chat-recordings-v242-20260902';
$transcriptionCanvasBuild = 'transcription-intelligence-home-v308-20260907';
$transcriptionCanvasBuild .= '-transcripts-s3-close';
$transcriptionCanvasBuild .= '-' . substr(hash('sha256', hash_file('sha256', __DIR__ . '/chat-transcription-canvas.js') . hash_file('sha256', __DIR__ . '/chat-transcription-canvas.css')), 0, 12);
$mediaOverlayBuild = 'chat-media-overlays-source-light-20260905';
$agentOverlayBuild = 'agent-updates-hidden-v206-20260901';
$agentIdentityBuild = 'cloud-agent-onboarding-readiness-v110-20261001';
$profileActivityBuild = 'profile-activity-safety-pa1-20261103';
$profileActivityBuild .= '-' . substr(hash('sha256', hash_file('sha256', __DIR__ . '/profile-activity-chat.js') . hash_file('sha256', __DIR__ . '/profile-activity-chat.css')), 0, 12);
$headerUiBuild = 'live-wiring-20260903-3';
$teamChatAdminBuild = 'team-chat-bootstrap-v236-20260905';
$teamChatAdminBuild .= '-' . substr(hash_file('sha256', __DIR__ . '/team-chat-admin-v109.js'), 0, 12);
$chatSettingsBuild = 'chat-settings-v239-canonical-20260905' . '-voice-v1352-chat-settings-v237-pa3c-assisted-phone-visitor-availability';
$chatSettingsBuild .= '-' . substr(hash_file('sha256', __DIR__ . '/chat-settings-v237.js'), 0, 12);
$notificationDrawerBuild = 'chat-notifications-recovery-20261016' . '-voice-v1351';
$notificationDrawerBuild .= '-profile-doorbell-pa3-20261103';
$activityBuild = 'agent-activity-v94-canonical-runtime-20260907';
$activityBuild .= '-' . substr(hash_file('sha256', __DIR__ . '/agent-activity-v94.js'), 0, 12);
$brainLearningBuild = 'brain-learning-history-v317-20260907-pr81-hotfix1';
$agentIntelligenceBuild = 'agent-chat-intelligence-v171-20260914';
$cognitivePresentationBuild = 'cognitive-presentation-footer-v2451-20260922';
$cognitiveCardsBuild = 'cognitive-cards-v520-20260918';
$cognitiveLearningBuild = 'cognitive-learning-v540-20260918';
$cognitivePlanningBuild = 'cognitive-planning-v550-20260918';
$cognitiveOrchestrationBuild = 'cognitive-orchestration-v560-20260919';
$cognitiveMemoryBuild = 'cognitive-memory-v570-20260919';
$cognitiveContextBuild = 'cognitive-context-v2420-20260922';
$cognitiveTurnBuild = 'cognitive-turn-v2430-20260922';
$cognitiveContinuityBuild = 'cognitive-continuity-v2440-20260922';
$cognitiveFollowthroughBuild = 'cognitive-followthrough-v2450-20260922';
$cognitiveSupervisionBuild = 'cognitive-supervision-v2460-20260922';
$cognitiveAutonomyBuild = 'cognitive-autonomy-v2470-20260922';
$cognitivePortfolioBuild = 'cognitive-portfolio-v2480-20260922';
$cognitiveForecastBuild = 'cognitive-forecast-v2490-20260922';
$cognitiveOptimizationBuild = 'cognitive-optimization-v2510-20260922';
$cognitiveResourceBudgetBuild = 'cognitive-resource-budget-v2520-20260922';
$cognitiveReplanningBuild = 'cognitive-replanning-v2530-20260922';
$cognitiveCommitmentProtectionBuild = 'cognitive-commitment-protection-v2540-20260922';
$cognitiveEconomicsBuild = 'cognitive-economics-v2550-20260923';
$cognitiveBudgetGovernanceBuild = 'cognitive-budget-governance-v2560-20260923';
$cognitiveValueRoiBuild = 'cognitive-value-roi-v2570-20260923';
$cognitiveDecisionCalibrationBuild = 'cognitive-decision-calibration-v2580-20260923';
$cognitiveCurrentStateBuild = 'cognitive-current-state-v2590-20260923';
$cognitivePresentationAssetBuild = $cognitivePresentationBuild . '-' . $cognitiveCurrentStateBuild . '-profile-priority-v1341-20261027-everyday-context-v1-greeting-preview-live-context';
$cognitivePresentationAssetBuild .= '-' . substr(hash('sha256',
    hash_file('sha256', __DIR__ . '/chat-cognitive-presentation-v510.js')
    . hash_file('sha256', __DIR__ . '/chat-cognitive-presentation-v510.css')
    . hash_file('sha256', __DIR__ . '/chat-ddd-live-v1.js')
    . (is_file(__DIR__.'/chat-ddd-tests-v10.js')?hash_file('sha256',__DIR__.'/chat-ddd-tests-v10.js'):'')
    . (is_file(__DIR__.'/chat-ddd-tests-v10.css')?hash_file('sha256',__DIR__.'/chat-ddd-tests-v10.css'):'')
    . hash_file('sha256', __DIR__ . '/chat-ddd-live-v1.css')
    . (is_file(__DIR__ . '/chat-ddd-productivity-v1.js') ? hash_file('sha256', __DIR__ . '/chat-ddd-productivity-v1.js') : '')
    . (is_file(__DIR__ . '/chat-ddd-productivity-v1.css') ? hash_file('sha256', __DIR__ . '/chat-ddd-productivity-v1.css') : '')
    . hash_file('sha256', __DIR__ . '/chat-ddd-icons-v1.js')
    . (is_file(__DIR__ . '/modules/ddd-wire-v1.js') ? hash_file('sha256', __DIR__ . '/modules/ddd-wire-v1.js') : '')
    . (is_file(__DIR__ . '/modules/ddd-editor-v1.js') ? hash_file('sha256', __DIR__ . '/modules/ddd-editor-v1.js') : '')
    . (is_file(__DIR__ . '/modules/ddd-body-v1.js') ? hash_file('sha256', __DIR__ . '/modules/ddd-body-v1.js') : '')
    . (is_file(__DIR__ . '/modules/ddd-pair-r30.js') ? hash_file('sha256', __DIR__ . '/modules/ddd-pair-r30.js') : '')
    . (is_file(__DIR__ . '/modules/ddd-hands-r7.js') ? hash_file('sha256', __DIR__ . '/modules/ddd-hands-r7.js') : '')
    . (is_file(__DIR__ . '/vp3-scene30.js') ? hash_file('sha256', __DIR__ . '/vp3-scene30.js') : '')
), 0, 12);
$notificationDrawerAssetBuild = $notificationDrawerBuild . '-' . $cognitiveContextBuild . '-' . $cognitiveTurnBuild . '-' . $cognitiveContinuityBuild . '-' . $cognitiveFollowthroughBuild . '-' . $cognitiveSupervisionBuild . '-' . $cognitiveAutonomyBuild . '-' . $cognitivePortfolioBuild . '-' . $cognitiveForecastBuild . '-' . $cognitiveOptimizationBuild . '-' . $cognitiveResourceBudgetBuild . '-' . $cognitiveReplanningBuild . '-' . $cognitiveCommitmentProtectionBuild . '-' . $cognitiveEconomicsBuild . '-' . $cognitiveBudgetGovernanceBuild . '-' . $cognitiveValueRoiBuild . '-' . $cognitiveDecisionCalibrationBuild . '-' . $cognitiveCurrentStateBuild . '-mission-notices-a5c8-20261011-profile-priority-v1341-20261027-eyes-v1342-activity-v1348r2-longfellow-r3';
$browserContextBuild = 'browser-context-v2130-20260919';
$notificationDrawerAssetBuild .= '-pa4b-' . substr(hash('sha256',hash_file('sha256',__DIR__.'/chat-notifications-drawer-v240.js').hash_file('sha256',__DIR__.'/chat-notifications-drawer-v240.css')),0,12);
$agentIdentityAssetBuild = $agentIdentityBuild . '-activation-v243-' . substr(hash_file('sha256', __DIR__.'/chat-agent-identity-v236.js'),0,12);
$cognitiveCardsAssetBuild = $cognitiveCardsBuild . '-memory-v570';
$onboardingActivationAssetBuild = 'activation-v243';

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Stonefellow-Runtime: ' . $runtimeBuild);
    header('X-Stonefellow-Chat-Controls: ' . $controlBuild);
    header('X-Stonefellow-Chat-Voice: ' . $voiceAssetBuild);
    header('X-Stonefellow-Chat-Voice-Feature: ' . $voiceCacheBuild);
    header('X-Stonefellow-Agent-UI: ' . $agentIdentityBuild);
    header('X-VP3-Agent-Intelligence: ' . $agentIntelligenceBuild);
    header('Permissions-Policy: microphone=(self), camera=(self)');
}

$chatShowStartupProgress = true;
ob_start();
require __DIR__ . '/chat-legacy-v108.php';
$html = (string)ob_get_clean();
$chatShellRendered = hrtime(true);
$phoneButton=vp3_phone_workspace_button_v1($user);
if($phoneButton!=='')$html=str_replace('<div class="chat-topbar-actions">','<div class="chat-topbar-actions">'.$phoneButton,$html);

$html = preg_replace(
    '~<script[^>]+src="[^"]*/chat-(?:v100|v107|v108)\.js[^\"]*"[^>]*></script>~i',
    '',
    $html
) ?? $html;

$chatScript = '<script src="' . e(url('/chat.js?v=101')) . '"></script>';
$html = str_replace($chatScript,
    '<script data-reply-endpoint="' . e(url('/api/phone-chat-reply-v1.php')) . '" src="'
    . e(url('/phone-chat-owner-reply-v1.js?v='.substr(hash_file('sha256',__DIR__.'/phone-chat-owner-reply-v1.js'),0,12))) . '"></script>'
    . '<link rel="stylesheet" href="'.e(url('/phone-media-review-v1.css?v='.substr(hash_file('sha256',__DIR__.'/phone-media-review-v1.css'),0,12))).'">'
    . '<script data-review-endpoint="'.e(url('/api/phone-tracking-v1.php')).'" src="'.e(url('/phone-media-review-owner-v1.js?v='.substr(hash_file('sha256',__DIR__.'/phone-media-review-owner-v1.js'),0,12))).'"></script>'
    . '<script src="'.e(url('/ad-offer-chat.js?v='.substr(hash_file('sha256',__DIR__.'/ad-offer-chat.js'),0,12))).'"></script>'
    . '<script defer src="'.e(url('/chat-needs-answer-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-needs-answer-v1.js'),0,12))).'"></script>'
    . '<script defer src="'.e(url('/companion-remote-host.js?v='.substr(hash_file('sha256',__DIR__.'/companion-remote-host.js'),0,12))).'"></script>'
    . '<link rel="stylesheet" href="'.e(url('/music-hosting-chat-v1.css?v='.substr(hash_file('sha256',__DIR__.'/music-hosting-chat-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/music-hosting-chat-v1.js?v='.substr(hash_file('sha256',__DIR__.'/music-hosting-chat-v1.js'),0,12))).'"></script>'
    . $chatScript, $html);
$html = str_replace('</head>', '<link rel="manifest" href="'.e(url('/main-feed.webmanifest')).'">'
    . '<link rel="apple-touch-icon" href="'.e(url('/assets/phone-pwa/icon-180.png')).'"></head>', $html);
// Keep the source fallback short and version it independently of unrelated controls.
$html = str_replace('chat.js?v=101', 'chat.js?v=' . $chatScriptVersion, $html);
$html = str_replace('chat-media-v86.js?v=95', 'chat-media-v86.js?v=' . substr(hash_file('sha256', __DIR__.'/chat-media-v86.js'),0,12), $html);
$html = str_replace('chat.css?v=206-source-light-20260905', 'chat.css?v=' . $chatStyleVersion, $html);
$html = str_replace('agent-activity-v94.js?v=101', 'agent-activity-v94.js?v=' . $activityBuild, $html);

// The Create (+) feature is retained in the legacy source for later use but is
// not part of the current Agent Chat header. This decision is server-side so no
// browser runtime is responsible for hiding it.
$html = str_replace('id="chatCreateMenu"', 'id="chatCreateMenu" hidden', $html);

$agentFeatureReady = false;
$activeUserAgent = null;
$requestedAgentRaw = trim((string)($_GET['agent'] ?? ''));
$setupRequested = (string)($_GET['setup'] ?? '') === '1';
$explicitSystemAgent = strcasecmp($requestedAgentRaw, 'system') === 0;
$requestedAgentId = (!$explicitSystemAgent && ctype_digit($requestedAgentRaw))
    ? max(0, (int)$requestedAgentRaw)
    : 0;
require_once __DIR__.'/includes/agent-chat-boundary-v380.php';
$agentDisplayName = VP3_CHAT_UNNAMED_AGENT_V1;
$agentInitialConversationId = 0;
$mainFeedConversationId = 0;
$agentOnboarding = false;
$canonicalProfileUrl = '';
$pdoForAgent = db();
$profileWebmcpReturn=null;
$profileWebmcpReturnToken=trim((string)($_GET['profile_webmcp_return']??''));
if($profileWebmcpReturnToken!==''){
    require_once __DIR__.'/includes/profile-webmcp-continuity-v195.php';
    if(!headers_sent()){
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }
    try{
        $returnProfile=$pdoForAgent&&function_exists('profile_for_user')?profile_for_user($pdoForAgent,(int)$user['id'],false):null;
        if(is_array($returnProfile)){
            $profileWebmcpReturn=vp3_profile_webmcp_return_consume_v195($returnProfile,$user,$profileWebmcpReturnToken,$pdoForAgent);
            if(is_array($profileWebmcpReturn)){
                // The consumed server context selects its exact source Agent and conversation, including system/zero.
                $requestedAgentId=(int)$profileWebmcpReturn['agent_id'];
                $explicitSystemAgent=$requestedAgentId===0;
                $requestedAgentRaw=$explicitSystemAgent?'system':(string)$requestedAgentId;
                $_GET['agent']=$requestedAgentRaw;
                $_GET['conversation_id']=(int)$profileWebmcpReturn['conversation_id'];
            }
        }
    }catch(Throwable $e){
        error_log('Profile WebMCP return consume failed: '.$e->getMessage());
        $profileWebmcpReturn=null;
    }
}

try {
    $agentFeatureReady = $pdoForAgent && user_agent_system_schema_ready_v236($pdoForAgent);
    if ($agentFeatureReady) {
        $chatOwnerId = (int)$user['id'];
        $feed = vp3_main_feed_v1($pdoForAgent, $chatOwnerId);
        // A saved system feed has agent ID zero. Only an account without a feed
        // needs a default identity. Explicit Agent links keep their own history.
        if ($requestedAgentRaw === '' && !$feed) {
            foreach (user_agents_list_v236($pdoForAgent, $chatOwnerId, true) as $ownedAgent) {
                if (empty($ownedAgent['is_profile_agent']) && $ownedAgent['agent_role'] !== 'profile') {
                    $activeUserAgent = $ownedAgent;
                    break;
                }
            }
        } else {
            if ($requestedAgentRaw === '') $requestedAgentId = $feed['agent_id'];
            if ($requestedAgentId > 0) {
                $candidate = user_agent_get_v236($pdoForAgent, $chatOwnerId, $requestedAgentId);
                if ($candidate && !empty($candidate['is_active'])) $activeUserAgent = $candidate;
            }
        }
        $requestedAgentId = (int)($activeUserAgent['id'] ?? 0);
        $agentDisplayName = vp3_owner_chat_name_v1($pdoForAgent, $chatOwnerId, $activeUserAgent);
        $recent = vp3_agent_chat_history_v380($pdoForAgent, $chatOwnerId, $activeUserAgent, (int)($feed['conversation_id'] ?? 0));
        $requestedConversation = vp3_agent_chat_conversation_v380(
            $pdoForAgent, (int)($_GET['conversation_id'] ?? 0), $chatOwnerId, $activeUserAgent
        );
        if ($feed && $feed['agent_id'] === $requestedAgentId && $profileWebmcpReturn === null) {
            $mainFeedConversationId = $feed['conversation_id'];
        }
        $agentInitialConversationId = (int)($requestedConversation['id'] ?? $mainFeedConversationId);
        if (!$agentInitialConversationId && $requestedAgentRaw !== '') {
            $agentInitialConversationId = (int)($recent[0]['id'] ?? 0);
        }
        if(is_array($profileWebmcpReturn)&&(int)$profileWebmcpReturn['conversation_id']===0)$agentInitialConversationId=0;

        // Onboarding is a persistent Agent skill: an existing Agent identity
        // must not hide unfinished required setup or selected optional tasks.
        $agentOnboarding = $setupRequested || (
            !$explicitSystemAgent
            && !user_agent_onboarding_dismissed_v236($pdoForAgent, (int)$user['id'])
        );
    }
} catch (Throwable $e) {
    $agentFeatureReady = false;
    $activeUserAgent = null;
    $requestedAgentId = 0;
    $agentDisplayName = VP3_CHAT_UNNAMED_AGENT_V1;
    $agentInitialConversationId = (int)$chatInitialConversationId;
}

if(is_array($profileWebmcpReturn)&&((int)($activeUserAgent['id']??0)!==(int)$profileWebmcpReturn['agent_id']||(int)$agentInitialConversationId!==(int)$profileWebmcpReturn['conversation_id']))$profileWebmcpReturn=null;
if(is_array($profileWebmcpReturn)){
    $returnStatus=e((string)($profileWebmcpReturn['status_text']??'Profile action status updated.'));
    $returnPhase=e((string)($profileWebmcpReturn['phase']??'viewed'));
    $profileWebmcpReturnMarkup='<section class="chat-profile-webmcp-return" data-profile-webmcp-return-card role="status"><small>PROFILE ACTION · '.strtoupper($returnPhase).'</small><strong>'.$returnStatus.'</strong><span>Continue this conversation with your Agent for the next step.</span></section>'
        .'<script data-profile-webmcp-return-cleanup>(function(){try{var u=new URL(location.href);if(u.searchParams.has("profile_webmcp_return")){u.searchParams.delete("profile_webmcp_return");history.replaceState(null,"",u.pathname+u.search+u.hash);}}catch(e){}})();</script>';
    $html=str_replace('<form class="chat-composer" id="chatForm">',$profileWebmcpReturnMarkup.'<form class="chat-composer" id="chatForm">',$html);
}

$chatApiEndpoint = $agentFeatureReady
    ? url('/api/chat-v236.php') . ($activeUserAgent ? '?agent=' . (int)$activeUserAgent['id'] : '')
    : url('/api/chat.php');
if (!$agentFeatureReady) {
    $mainFeedConversationId = (int)($mainFeedId ?? 0);
    $agentInitialConversationId = (int)$chatInitialConversationId;
}
$workingAttentionBinding = vp3_catch_up_page_binding_v1($user);
require_once __DIR__.'/includes/profile-analytics-destination-v1.php';
require_once __DIR__.'/includes/marketing-followthrough-destination-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
$profileAnalyticsRequested = vp3_profile_analytics_destination_request_v1($profileAnalyticsOriginalQuery);
$profileAnalyticsDestination = vp3_profile_analytics_destination_bind_v1(
    $profileAnalyticsRequested,(int)$user['id'],(int)($activeUserAgent['id']??0),
    $agentInitialConversationId,$workingAttentionBinding,url('/chat.php'),
    $profileAnalyticsRequested!==null && vp3_participant_scope_v1()===null
        && has_permission('account.access',$user) && has_permission('chat.access',$user)
        && personal_capability_has_v242('profile_agent.access',$user)
        && personal_capability_has_v242('profile_chat.access',$user)
);
$marketingFollowthroughRequested = vp3_marketing_followthrough_destination_request_v1($marketingFollowthroughOriginalQuery);
$marketingFollowthroughDestination = vp3_marketing_followthrough_destination_bind_v1(
    $marketingFollowthroughRequested,(int)$user['id'],(int)($activeUserAgent['id']??0),
    $agentInitialConversationId,$workingAttentionBinding,url('/chat.php'),
    $marketingFollowthroughRequested!==null && vp3_participant_scope_v1()===null
        && has_permission('account.access',$user) && has_permission('chat.access',$user)
        && personal_capability_has_v242('profile_agent.access',$user)
        && personal_capability_has_v242('profile_chat.access',$user),$pdoForAgent
);

$mainFeedDestination = $agentFeatureReady && $profileWebmcpReturn === null
        && vp3_participant_scope_v1() === null && !in_array($activeUserAgent['agent_role'] ?? '', ['platform_admin','profile'], true)
        ? ($feed ?? null) : null;
if ($agentFeatureReady) {
    // A cross-Agent Main Feed is a navigation link only. Never include the other Agent's history.
    if ($mainFeedDestination && $mainFeedDestination['agent_id'] !== (int)($activeUserAgent['id'] ?? 0)) {
        array_unshift($recent,['id'=>$mainFeedDestination['conversation_id'],'is_main_feed'=>1,'title'=>'Main Feed']);
        $recent = array_slice($recent,0,50);
    }
}

// One sidebar authority: render the shared member sidebar once and replace the
// complete legacy sidebar as a unit. Chat contributes only its recent-history
// rows and New Chat button behavior; navigation links come exclusively from
// includes/main-sidebar.php.
$mainSidebarUser = $user;
$mainSidebarActive = 'chat';
require_once __DIR__.'/includes/hardware-builds-config-v1.php';
if(($_GET['hardware_builds']??null)==='1'&&vp3_hardware_builds_enabled_v1()&&has_permission('account.access',$user))$mainSidebarActive='hardware_builds';
if(($_GET['hardware_owned']??null)==='1'&&vp3_hardware_builds_enabled_v1()&&has_permission('account.access',$user))$mainSidebarActive='hardware_builds';
if(($_GET['hardware_store']??null)==='1'&&(string)setting('vp3_hardware_store_enabled_v1','1')==='1'&&has_permission('account.access',$user))$mainSidebarActive='hardware_store';
$mainSidebarUseNewChatButton = true;
$mainSidebarPrivateDraft = $mainFeedDestination && has_permission('account.access',$user)
    && schema_metadata_table_exists($pdoForAgent, 'agent_main_feeds_v1');
$mainSidebarHistoryRows = isset($recent) && is_array($recent) ? $recent : [];
ob_start();
require __DIR__ . '/includes/main-sidebar.php';
$canonicalSidebarHtml = (string)ob_get_clean();
unset($mainSidebarPrivateDraft, $mainSidebarUser, $mainSidebarActive, $mainSidebarUseNewChatButton, $mainSidebarHistoryRows);
$html = preg_replace(
    '~<aside class="chat-sidebar" id="chatSidebar">.*?</aside>~s',
    $canonicalSidebarHtml,
    $html,
    1
) ?? $html;

$agentChatBootstrap = '<script data-user-agent-chat-v236>(function(){"use strict";var cfg=window.STONEFELLOW_CHAT||{};cfg.endpoint='
    . json_encode($chatApiEndpoint, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    . ';cfg.processRoutes='.json_encode(array_map('basename',glob(__DIR__.'/api/*.php')?:[]),JSON_HEX_TAG|JSON_UNESCAPED_SLASHES)
    . ';cfg.processActions='.json_encode(array_keys(is_file(__DIR__.'/includes/cloud-action-names-v1.php')?require __DIR__.'/includes/cloud-action-names-v1.php':[]),JSON_HEX_TAG)
    . ';cfg.workingAttentionBinding=' . json_encode($workingAttentionBinding)
    . ';cfg.profileAnalyticsDestination=' . json_encode($profileAnalyticsDestination,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)
    . ';cfg.marketingFollowthroughDestination=' . json_encode($marketingFollowthroughDestination,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)
    . ';cfg.agentId=' . (int)($activeUserAgent['id'] ?? 0)
    . ';cfg.autoGreetEnabled=' . (chat_settings_agent_auto_greet_enabled_v237($pdoForAgent, $user) ? 'true' : 'false')
    . ';cfg.mainFeedDestination=' . json_encode($mainFeedDestination)
    . ';cfg.mainFeedConversationId=' . (int)$mainFeedConversationId
    . ';cfg.initialConversationId=' . (int)$agentInitialConversationId . ';window.STONEFELLOW_AGENT_IDENTITY_V236={'
    . 'displayName:' . json_encode($agentDisplayName, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)
    . ',systemName:' . json_encode(VP3_CHAT_UNNAMED_AGENT_V1)
    . ',agentId:' . (int)($activeUserAgent['id'] ?? 0)
    . ',showOnboarding:' . ($agentFeatureReady && $agentOnboarding ? 'true' : 'false')
    . ',forceOnboarding:' . ($agentFeatureReady && $setupRequested ? 'true' : 'false')
    . ',agentVoiceEnabled:' . (member_agent_voice_enabled($user) ? 'true' : 'false')
    . ',chatSettingsEndpoint:' . json_encode(url('/api/chat-settings-v237.php'), JSON_UNESCAPED_SLASHES)
    . ',endpoint:' . json_encode(url('/api/user-agent-system-v236.php'), JSON_UNESCAPED_SLASHES)
    . ',chatBaseUrl:' . json_encode(url('/chat.php'), JSON_UNESCAPED_SLASHES)
    . ',accountUrl:' . json_encode(url('/account.php#agents-data'), JSON_UNESCAPED_SLASHES)
    . ',profileAgentEndpoint:' . json_encode(url('/api/profile-agent.php'), JSON_UNESCAPED_SLASHES)
    . ',profileAgentUrl:' . json_encode(url('/profile-agent.php'), JSON_UNESCAPED_SLASHES)
    . ',csrf:' . json_encode(csrf_token(), JSON_UNESCAPED_SLASHES)
    . '};})();</script>';

$voiceBootstrap = '<script data-chat-voice-pre>(function(){"use strict";var b=document.getElementById("chatVoiceButton");window.STONEFELLOW_CHAT_VOICE_BOOT={button:b,legacyDormant:true};if(b){b.id="chatVoiceButtonLegacyDormant";b.disabled=false;}})();</script>';
$voiceDiagnostics = '<script src="' . e(url('/chat-voice-diagnostics-v1.js?v=' . substr(hash_file('sha256', __DIR__.'/chat-voice-diagnostics-v1.js'),0,12))) . '"></script>';
$navigationScript = '<script src="' . e(url('/page-navigation-v1.js?v=' . substr(hash_file('sha256', __DIR__.'/page-navigation-v1.js'),0,12))) . '"></script>';
$startupRequests = '<script src="' . e(url('/chat-startup-requests-v1.js?v=' . substr(hash_file('sha256', __DIR__.'/chat-startup-requests-v1.js'),0,12))) . '"></script>';
$connectionDiagnostics = '<script src="' . e(url('/chat-connection-diagnostics-v1.js?v=' . substr(hash_file('sha256', __DIR__.'/chat-connection-diagnostics-v1.js'),0,12))) . '"></script>';
require_once __DIR__.'/includes/agent-connection-youtube-playback-v1.php';
$youtubePdo = db();
$youtubeConfig = [
    'ownerId'=>(int)$user['id'],
    'endpoint'=>url('/api/chat-youtube-playback-v1.php'),
    'connections'=>url('/connections.php?app=youtube#connections-app-youtube'),
    'csrf'=>csrf_token(),
    'proactive'=>$youtubePdo && vp3_youtube_picks_ready_v1($youtubePdo)
        && (bool)vp3_youtube_picks_settings_v1($youtubePdo, (int)$user['id'])['proactive'],
    'captureKey'=>$youtubePdo && vp3_youtube_playback_ready_v1($youtubePdo)
        ? vp3_youtube_capture_key_v1($youtubePdo, (int)$user['id']) : '',
    'watchCapture'=>$youtubePdo && vp3_youtube_watch_ready_v1($youtubePdo)
        && vp3_youtube_watch_research_enabled_v1($youtubePdo, (int)$user['id']),
    'resumeCapture'=>$youtubePdo && vp3_youtube_playhead_ready_v1($youtubePdo),
    'playlistReady'=>$youtubePdo && vp3_youtube_playlists_ready_v1($youtubePdo),
];
$youtubeChatRuntime = '<script>window.VP3_YOUTUBE_PLAYBACK_V1='
    .json_encode($youtubeConfig, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-youtube-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-youtube-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/chat-youtube-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-youtube-v1.js'),0,12))).'" async></script>';
$musicChatRuntime = '<script>window.VP3_MUSIC_CHAT_CONFIG_V1='
    .json_encode(['endpoint'=>url('/api/music-chat-v1.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0)], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    .'<link rel="stylesheet" href="'.e(url('/assets/css/music-chat-v1.css?v='.substr(hash_file('sha256',__DIR__.'/assets/css/music-chat-v1.css'),0,12))).'">'
    .'<script src="'.e(url('/assets/js/music-chat-v1.js?v='.substr(hash_file('sha256',__DIR__.'/assets/js/music-chat-v1.js'),0,12))).'"></script>'
    .'<script>window.VP3_MUSIC_HISTORY_CONFIG_V1='
    .json_encode(['endpoint'=>url('/api/music-history-v1.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0)], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    .'<link rel="stylesheet" href="'.e(url('/assets/css/music-history-v1.css?v='.substr(hash_file('sha256',__DIR__.'/assets/css/music-history-v1.css'),0,12))).'">'
    .'<script src="'.e(url('/assets/js/music-history-v1.js?v='.substr(hash_file('sha256',__DIR__.'/assets/js/music-history-v1.js'),0,12))).'"></script>'
    .'<script>window.VP3_MUSIC_PREFERENCES_V1_CONFIG='
    .json_encode(['endpoint'=>url('/api/music-preferences-v1.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0)], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    .'<link rel="stylesheet" href="'.e(url('/assets/css/music-preferences-v1.css?v='.substr(hash_file('sha256',__DIR__.'/assets/css/music-preferences-v1.css'),0,12))).'">'
    .'<script src="'.e(url('/assets/js/music-preferences-v1.js?v='.substr(hash_file('sha256',__DIR__.'/assets/js/music-preferences-v1.js'),0,12))).'"></script>'
    .'<script>window.VP3_MUSIC_SESSION_V1_CONFIG='
    .json_encode(['endpoint'=>url('/api/music-session-v1.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0)], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    .'<link rel="stylesheet" href="'.e(url('/assets/css/music-session-v1.css?v='.substr(hash_file('sha256',__DIR__.'/assets/css/music-session-v1.css'),0,12))).'">'
    .'<script src="'.e(url('/assets/js/music-session-v1.js?v='.substr(hash_file('sha256',__DIR__.'/assets/js/music-session-v1.js'),0,12))).'"></script>'
    .'<script>window.VP3_MUSIC_DISCOVERY_V1_CONFIG='
    .json_encode(['endpoint'=>url('/api/music-discovery-v1.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0)], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    .'<link rel="stylesheet" href="'.e(url('/assets/css/music-discovery-v1.css?v='.substr(hash_file('sha256',__DIR__.'/assets/css/music-discovery-v1.css'),0,12))).'">'
    .'<script src="'.e(url('/assets/js/music-discovery-v1.js?v='.substr(hash_file('sha256',__DIR__.'/assets/js/music-discovery-v1.js'),0,12))).'"></script>'
    .'<script>window.VP3_MUSIC_PERFORMANCE_V1_CONFIG='
    .json_encode(['endpoint'=>url('/api/music-performance-v1.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0),'workingAttentionBinding'=>$workingAttentionBinding], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    .'<link rel="stylesheet" href="'.e(url('/chat-music-performance-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-music-performance-v1.css'),0,12))).'">'
    .'<script src="'.e(url('/chat-music-performance-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-music-performance-v1.js'),0,12))).'"></script>';
$html = preg_replace(
    '~(<script[^>]+src="[^"]*/chat\.js\?v=[^"]+"[^>]*></script>)~i',
    $navigationScript . $agentChatBootstrap . $voiceBootstrap . $connectionDiagnostics . $startupRequests . $voiceDiagnostics . '$1' . $youtubeChatRuntime . $musicChatRuntime,
    $html,
    1
) ?? $html;

$debugMarker = '<span id="chatRuntimeDebug" hidden data-chat-build="' . e($controlBuild) . '"></span>';
$welcomeAnchor = '<div id="chatWelcome" hidden></div>';
$liveContextHost = '<section id="chatLiveContext" aria-label="Agent check-in" hidden></section>';
$html = str_replace($welcomeAnchor, $debugMarker . $welcomeAnchor . $liveContextHost, $html);

// The orb opens Top of Mind. Keep the detailed Brief available to that shared pane
// without adding a second launcher to the composer or gating the cognitive runtime.

$cognitiveBriefMarkup = <<<'HTML'
<section class="chat-agent-brief-popover" id="chatAgentBriefPopover" hidden aria-label="Agent Brief">
  <header class="chat-agent-brief-head">
    <div><small>Agent Brief</small><strong>Your Agent status and priorities</strong></div>
    <button class="chat-agent-brief-close" type="button" data-agent-brief-close aria-label="Close Agent Brief">×</button>
  </header>
  <div class="chat-agent-brief-body" data-agent-brief-content aria-live="polite" aria-busy="true">
    <div class="chat-agent-brief-status"><span><i class="chat-agent-brief-dot"></i>Agent</span><small>Loading…</small></div>
  </div>
  <footer class="chat-agent-brief-footer">
    <button type="button" data-prompt="Catch me up" data-preserve-chat-draft>Catch me up</button>
    <button type="button" data-agent-brief-brain>Agent Brain</button>
    <button type="button" data-agent-brief-history>History</button>
    <button type="button" data-agent-brief-notifications>Notifications</button>
  </footer>
</section>
HTML;
$html = str_replace(
    '<form class="chat-composer" id="chatForm">',
    $cognitiveBriefMarkup . '<div id="chatNeedsAnswer" hidden><button type="button">Needs my answer</button> <span role="status"></span></div><form class="chat-composer" id="chatForm">',
    $html
);

$hardening = '<style data-chat-overlay-removal-v206>.agent-update-overlay,.agent-updates-overlay,#chatRecordingsCanvas,.chat-recordings-canvas{display:none!important}</style>'
    . '<script data-chat-ui-hardening-v206>(function(){"use strict";var selector="#agentNextMovesCanvas,.agent-next-canvas-v97,.agent-next-moves,.agent-proactive-panel,.agent-update-overlay,.agent-updates-overlay,#chatRecordingsCanvas,.chat-recordings-canvas";var purge=function(){document.querySelectorAll(selector).forEach(function(el){el.remove();});};purge();var o=new MutationObserver(purge);o.observe(document.documentElement,{childList:true,subtree:true});window.addEventListener("pagehide",function(){o.disconnect();},{once:true});})();</script>';

$composerControls = '<style data-chat-controls-v142>'
    . '.chat-sidebar-sections .chat-history-label{padding:7px 10px 5px;}'
    . '.chat-sidebar-nav{gap:0;padding:0 1px 2px;}'
    . '.chat-sidebar-nav-link{min-height:28px;padding:3px 9px;line-height:1.05;}'
    . '.chat-sidebar-nav-link>span{height:18px;}'
    . '.chat-sidebar-nav-link strong{line-height:1.05;}'
    . '.chat-recording-card{display:grid;gap:9px;min-height:44px;padding:9px 10px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;color:inherit;}'
    . '.chat-recording-card:hover,.chat-recording-card:focus-within{border-color:#d1d5db;background:#f9fafb;}'
    . '.chat-recording-card-head{display:flex;align-items:center;justify-content:space-between;gap:12px;min-width:0;}'
    . '.chat-recording-card-head>span{display:grid;min-width:0;gap:3px;}'
    . '.chat-recording-card strong{overflow:hidden;color:#111827;font-size:.72rem;text-overflow:ellipsis;white-space:nowrap;}'
    . '.chat-recording-card small{color:#6b7280;font-size:.59rem;}'
    . '.chat-transcription-audio{display:block;width:100%;min-width:0;height:34px;}'
    . '.chat-profile-webmcp-return{display:grid;gap:4px;margin:0 auto 10px;max-width:760px;padding:10px 12px;border:1px solid #e5e7eb;border-radius:10px;background:#fff;box-shadow:0 6px 18px rgba(17,24,39,.05);}'
    . '.chat-profile-webmcp-return small{font-size:.58rem;color:#6b7280;letter-spacing:.06em;}'
    . '.chat-profile-webmcp-return strong{font-size:.76rem;color:#111827;}'
    . '.chat-profile-webmcp-return span{font-size:.66rem;color:#6b7280;}'
    . '.chat-topbar{position:relative;isolation:isolate;}'
    . '.chat-topbar::after{content:"";position:absolute;inset:0;pointer-events:none;opacity:0;z-index:0;transition:opacity .16s ease,background .16s ease,box-shadow .16s ease;}'
    . '.chat-topbar>*{position:relative;z-index:1;}'
    . 'body[data-stonefellow-agent-state="listening"] .chat-topbar::after{opacity:1;background:linear-gradient(90deg,rgba(88,166,255,.16),rgba(88,166,255,.045));box-shadow:inset 0 -3px 0 #58a6ff;}'
    . 'body[data-stonefellow-agent-state="processing"] .chat-topbar::after{opacity:1;background:linear-gradient(90deg,rgba(73,209,125,.16),rgba(73,209,125,.045));box-shadow:inset 0 -3px 0 #49d17d;}'
    . 'body[data-stonefellow-agent-state="speaking"] .chat-topbar::after{opacity:1;background:linear-gradient(90deg,rgba(88,166,255,.16),rgba(88,166,255,.045));box-shadow:inset 0 -3px 0 #58a6ff;}'
    . '</style>';

$railLayout = '<style data-team-rail-layout-v111>'
    . '.sf-online-rail-v109{top:var(--sf-chat-header-bottom,58px)!important;}'
    . 'body.sf-team-rail-active .chat-main{padding-right:0!important;}'
    . 'body.sf-team-rail-active .chat-thread{padding-right:68px!important;}'
    . 'body.sf-team-rail-active .chat-composer-shell{padding-right:68px!important;}'
    . '@media(max-width:820px){.sf-online-rail-v109{display:none!important;}body.sf-team-rail-active .chat-main{padding-right:0!important;}body.sf-team-rail-active .chat-thread{padding-right:0!important;}body.sf-team-rail-active .chat-composer-shell{padding-right:0!important;}}'
    . '</style>'
    . '<script data-team-rail-anchor-v111>(function(){var setTop=function(){var h=document.querySelector(".chat-topbar");if(!h)return;document.documentElement.style.setProperty("--sf-chat-header-bottom",Math.ceil(h.getBoundingClientRect().bottom)+"px");};setTop();window.addEventListener("resize",setTop,{passive:true});})();</script>';

$headerUiRuntime = '<link rel="stylesheet" data-chat-header-ui-server href="' . e(url('/chat-header-ui.css?v=' . $headerUiBuild)) . '">';
$agentIntelligenceRuntime = '';
$mediaOverlayRuntime = '<link rel="stylesheet" data-chat-media-overlays href="' . e(url('/chat-media-overlays.css?v=' . $mediaOverlayBuild)) . '">';

$recordingLibraryRuntime = has_permission('artist_listening.access', $user)
    ? '<script>window.STONEFELLOW_CHAT_RECORDINGS_V242_CONFIG={persistEndpoint:'
        . json_encode(url('/api/chat-recordings-v242.php'), JSON_UNESCAPED_SLASHES)
        . ',libraryEndpoint:' . json_encode(url('/api/artist-recordings-v198.php'), JSON_UNESCAPED_SLASHES)
        . ',csrf:' . json_encode(csrf_token(), JSON_UNESCAPED_SLASHES)
        . '};window.STONEFELLOW_RECORDINGS_V198_CONFIG={endpoint:'
        . json_encode(url('/api/artist-recordings-v198.php'), JSON_UNESCAPED_SLASHES)
        . ',csrf:' . json_encode(csrf_token(), JSON_UNESCAPED_SLASHES)
        . ',artistListeningUrl:' . json_encode(url('/artist-listening.php'), JSON_UNESCAPED_SLASHES)
        . ',listeningEndpoint:' . json_encode(url('/api/artist-listening.php'), JSON_UNESCAPED_SLASHES)
        . ',intelligenceEndpoint:' . json_encode(url('/api/artist-listening-intelligence-v300.php'), JSON_UNESCAPED_SLASHES)
        . ',transcriptFollowupsEndpoint:' . json_encode(url('/api/initiative-research-status-v1.php'), JSON_UNESCAPED_SLASHES)
        . ',persistEndpoint:' . json_encode(url('/api/chat-recordings-v242.php'), JSON_UNESCAPED_SLASHES)
        . '};</script>'
        . '<link rel="stylesheet" data-chat-transcription-canvas href="' . e(url('/chat-transcription-canvas.css?v=' . $transcriptionCanvasBuild)) . '">'
        . '<script data-chat-recordings-v242 data-recording-persistence-build="' . e($recordingPersistenceBuild) . '" src="' . e(url('/chat-recordings-v242.js?v=' . $recordingPersistenceBuild)) . '"></script>'
        . '<script data-artist-recordings-v198 data-recording-ui-build="' . e($recordingUiBuild) . '" src="' . e(url('/artist-listening-recordings.js?v=' . $recordingUiBuild)) . '"></script>'
        . '<script data-chat-transcription-canvas data-transcription-canvas-build="' . e($transcriptionCanvasBuild) . '" src="' . e(url('/chat-transcription-canvas.js?v=' . $transcriptionCanvasBuild)) . '"></script>'
        . '<link rel="stylesheet" href="' . e(url('/chat-homeserver-transcription-import.css?v=1')) . '">'
        . '<script>window.STONEFELLOW_HS_TRANSCRIPTION_IMPORT={endpoint:' .
          json_encode(url('/api/homeserver-transcription-import-v1.php'),JSON_UNESCAPED_SLASHES) .
          ',csrf:' . json_encode(csrf_token(),JSON_UNESCAPED_SLASHES) . '};</script>'
        . '<script src="' . e(url('/chat-homeserver-transcription-import.js?v=interactive-transfer-section7-20261004')) . '"></script>'
    : '';

$voiceConfig = '<script data-chat-voice-config>window.STONEFELLOW_AGENT_CONTEXT={userId:' . (int)$user['id'] . ',surface:"chat",trackId:0,projectId:0,conversationId:' . (int)$agentInitialConversationId . ',taskTitle:"Agent Chat",taskKey:"chat",csrf:' . json_encode(csrf_token()) . ',proactiveEndpoint:' . json_encode(url('/api/agent-proactive-v93.php')) . '};</script>';

$agentIdentityRuntime = $agentFeatureReady
    ? '<link rel="stylesheet" data-chat-agent-identity-v236 href="' . e(url('/chat-agent-identity-v236.css?v=' . $agentIdentityAssetBuild)) . '">'
        . '<script data-chat-agent-identity-v236 src="' . e(url('/chat-agent-identity-v236.js?v=' . $agentIdentityAssetBuild)) . '"></script>'
    : '';

$profileActivityRuntime = $agentFeatureReady && $pdoForAgent && profile_agent_schema_ready($pdoForAgent)
    ? '<link rel="stylesheet" data-profile-activity-chat href="' . e(url('/profile-activity-chat.css?v=' . $profileActivityBuild)) . '">'
        . '<script data-profile-activity-chat src="' . e(url('/profile-activity-chat.js?v=' . $profileActivityBuild)) . '"></script>'
    : '';

$profileDoorbellBuild='profile-doorbell-pa3-'.substr(hash('sha256',hash_file('sha256',__DIR__.'/profile-visitor-doorbell-pa3.js').hash_file('sha256',__DIR__.'/profile-visitor-doorbell-pa3.css')),0,12);
$profileCallsBuild='profile-calls-pa3c-'.substr(hash('sha256',hash_file('sha256',__DIR__.'/profile-calls-pa3c.js').hash_file('sha256',__DIR__.'/profile-calls-pa3c.css')),0,12);
$profileCallActivityBuild='profile-call-activity-pa3c-'.substr(hash('sha256',hash_file('sha256',__DIR__.'/profile-call-activity-pa3c.js').hash_file('sha256',__DIR__.'/profile-call-activity-pa3c.css')),0,12);
$profileCallsRuntime=$profileActivityRuntime!==''
    ? '<link rel="stylesheet" data-profile-calls-pa3c href="'.e(url('/profile-calls-pa3c.css?v='.$profileCallsBuild)).'">'
        .'<link rel="stylesheet" href="'.e(url('/profile-call-activity-pa3c.css?v='.$profileCallActivityBuild)).'">'
        .'<div id="profileCallActivityPa3c" data-api="'.e(url('/api/profile-call-activity-pa3c.php')).'" data-csrf="'.e(csrf_token()).'" hidden></div>'
        .'<script src="'.e(url('/profile-call-activity-pa3c.js?v='.$profileCallActivityBuild)).'"></script>'
        .'<script>window.VP3_PROFILE_CALLS_PA3C='.json_encode([
            'role'=>'owner','endpoint'=>url('/api/profile-calls-pa3c.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).';</script>'
        .'<script data-profile-calls-pa3c src="'.e(url('/profile-calls-pa3c.js?v='.$profileCallsBuild)).'"></script>'
    : '';
$profileReplyStatusRuntime='<link rel="stylesheet" href="'.e(url('/profile-owner-reply-status-v1.css?v='.substr(hash_file('sha256',__DIR__.'/profile-owner-reply-status-v1.css'),0,12))).'">'
    .'<script src="'.e(url('/profile-owner-reply-status-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-owner-reply-status-v1.js'),0,12))).'"></script>';
$profileDoorbellRuntime=$profileActivityRuntime!==''
    ? $profileReplyStatusRuntime.'<link rel="stylesheet" data-profile-doorbell-pa3 href="'.e(url('/profile-visitor-doorbell-pa3.css?v='.$profileDoorbellBuild)).'">'
        .'<script>window.VP3_PROFILE_DOORBELL_PA3='.json_encode([
            'endpoint'=>url('/api/chat-notifications-brain-v240.php'),
            'ownerEndpoint'=>url('/api/profile-agent.php'),
            'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).';</script>'
        .'<script src="'.e(url('/profile-owner-knowledge-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-owner-knowledge-v1.js'),0,12))).'"></script>'
        .'<link rel="stylesheet" href="'.e(url('/profile-owner-followthrough-v1.css?v='.substr(hash_file('sha256',__DIR__.'/profile-owner-followthrough-v1.css'),0,12))).'">'
        .'<script src="'.e(url('/profile-owner-followthrough-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-owner-followthrough-v1.js'),0,12))).'"></script>'
        .'<script data-profile-doorbell-pa3 src="'.e(url('/profile-visitor-doorbell-pa3.js?v='.$profileDoorbellBuild)).'"></script>'
    : '';

$profileSpeechBuild='profile-speech-pa4a-'.substr(hash('sha256',hash_file('sha256',__DIR__.'/profile-speech-pa4a.js').hash_file('sha256',__DIR__.'/profile-speech-pa4a.css')),0,12);
$profileSpeechRuntime=$profileActivityRuntime!==''
    ? '<link rel="stylesheet" data-profile-speech-pa4a href="'.e(url('/profile-speech-pa4a.css?v='.$profileSpeechBuild)).'">'
        .'<script>window.VP3_PROFILE_SPEECH_PA4A='.json_encode([
            'endpoint'=>url('/api/profile-speech-pa4a.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],
        ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).';</script>'
        .'<script data-profile-speech-pa4a src="'.e(url('/profile-speech-pa4a.js?v='.$profileSpeechBuild)).'"></script>'
    : '';

$chatSettingsRuntime = '<link rel="stylesheet" data-chat-settings-canonical href="' . e(url('/chat-settings-v237.css?v=' . $chatSettingsBuild)) . '">'
    . '<script data-chat-settings-config>window.STONEFELLOW_CHAT_SETTINGS='
    . json_encode([
        'endpoint'=>url('/api/chat-settings-v237.php'),
        'csrf'=>csrf_token(),
        'build'=>$chatSettingsBuild,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    . ';</script>'
    . '<script data-chat-settings-canonical src="' . e(url('/chat-settings-v237.js?v=' . $chatSettingsBuild)) . '"></script>';

require_once __DIR__.'/includes/agent-specialist-management-http-v1.php';
$specialistManagementBuild = substr(hash('sha256',
    hash_file('sha256', __DIR__.'/chat-specialist-management-v1.js')
    .hash_file('sha256', __DIR__.'/chat-specialist-management-v1.css')
    .hash_file('sha256', __DIR__.'/specialist-usage-v1.js')
    .hash_file('sha256', __DIR__.'/specialist-usage-v1.css')), 0, 12);
if (has_permission('account.access', $user)
    && (!function_exists('vp3_participant_scope_v1') || vp3_participant_scope_v1() === null)) {
    $chatSettingsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-specialist-management-v1.css?v='.$specialistManagementBuild)).'">'
        .'<link rel="stylesheet" href="'.e(url('/specialist-usage-v1.css?v='.$specialistManagementBuild)).'">'
        .'<script>window.STONEFELLOW_SPECIALIST_MANAGEMENT='.json_encode([
            'endpoint'=>url('/api/specialist-management-v1.php'), 'csrf'=>csrf_token(),
            'usageEndpoint'=>url('/api/specialist-usage-v1.php'), 'ownerId'=>(int)$user['id'],
            'ownerBinding'=>vp3_specialist_management_http_binding_v1($user, session_id(), csrf_token()),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES).';</script>'
        .'<script src="'.e(url('/specialist-usage-v1.js?v='.$specialistManagementBuild)).'"></script>'
        .'<script src="'.e(url('/chat-specialist-management-v1.js?v='.$specialistManagementBuild)).'"></script>';
}

$cognitiveCardsRuntime = '<link rel="stylesheet" data-cognitive-cards-v520 href="' . e(url('/chat-cognitive-cards-v520.css?v=' . $cognitiveCardsAssetBuild . '-' . $onboardingActivationAssetBuild)) . '">'
    . '<script data-cognitive-cards-config>window.VP3_COGNITIVE_CARDS_V520='
    . json_encode([
        'endpoint'=>url('/api/cognitive-cards-v520.php'),
        'csrf'=>csrf_token(),
        'agentId'=>(int)($activeUserAgent['id'] ?? 0),
        'maxBatch'=>20,
        'build'=>$cognitiveCardsBuild,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    . ';</script>'
    . '<script data-cognitive-cards-v520 src="' . e(url('/chat-cognitive-cards-v520.js?v=' . $cognitiveCardsAssetBuild . '-' . $onboardingActivationAssetBuild)) . '"></script>';

$specialistPresence = [];
$profileWorkspaceRuntime = '';
if ($pdoForAgent && has_permission('account.access',$user) && has_permission('chat.access',$user)) {
    $specialistPresence['planning'] = 'unavailable';
    $specialistPresence['gmail'] = 'unavailable';
    $specialistPresence['media'] = 'idle';
    $specialistPresence['curiosity'] = 'idle';
    $specialistPresence['connected-sites'] = 'idle';
    require_once __DIR__.'/includes/participant-updates-v1.php';
    require_once __DIR__.'/includes/schema-metadata.php';
    if (vp3_participant_scope_v1() === null && schema_metadata_table_exists($pdoForAgent,'vp3_phone_arrival_rules_v1')) {
        $specialistPresence['location'] = 'unavailable';
    }
    if (vp3_participant_scope_v1() === null && schema_metadata_table_exists($pdoForAgent,'phone_browser_calls_v1')) {
        require_once __DIR__.'/includes/agent-operator-specialist-v1.php';
        $operatorPresence = vp3_operator_call_status_v1($pdoForAgent,$user,(int)($activeUserAgent['id']??0),0,time());
        if ($operatorPresence !== null) $specialistPresence['operator'] = $operatorPresence['state'];
    }
    if (vp3_participant_scope_v1() === null
        && personal_capability_has_v242('profile_agent.access', $user)
        && personal_capability_has_v242('profile_chat.access', $user)) {
        $specialistPresence['profile'] = 'idle';
        $profileWorkspaceRuntime = ($profileDoorbellRuntime===''?$profileReplyStatusRuntime:'').'<link rel="stylesheet" href="'.e(url('/profile-agent-analytics.css?v='.substr(hash_file('sha256',__DIR__.'/profile-agent-analytics.css'),0,12))).'">'
            . '<script src="'.e(url('/profile-agent-analytics.js?v='.substr(hash_file('sha256',__DIR__.'/profile-agent-analytics.js'),0,12))).'"></script>'
            . '<link rel="stylesheet" href="'.e(url('/profile-specialist-workspace-v1.css?v='.substr(hash_file('sha256',__DIR__.'/profile-specialist-workspace-v1.css'),0,12))).'">'
            . '<script>window.VP3_PROFILE_WORKSPACE_V1='.json_encode([
                'endpoint'=>url('/api/profile-specialist-workspace-v1.php'),
                'csrf'=>csrf_token(),'ownerKey'=>(string)$user['id'],
                'agentId'=>(int)($activeUserAgent['id']??0),'workingAttentionBinding'=>$workingAttentionBinding,
                'profileUrl'=>url('/profile-agent.php'),'chatUrl'=>url('/chat.php'),
            ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).';</script>'
            . '<script src="'.e(url('/profile-specialist-workspace-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-specialist-workspace-v1.js'),0,12))).'"></script>';
    }
    if (has_permission('artist_listening.access',$user)) {
        $specialistPresence['transcripts'] = 'idle';
    }
    if (agent_brain_schema_ready() && personal_capability_has_v242('agent_brain.access',$user)) {
        $specialistPresence['tasks'] = 'unavailable';
    }
    try {
        require_once __DIR__.'/includes/agent-image-generation-v1.php';
        vp3_image_queue_ready_v1($pdoForAgent,$user);
        $specialistPresence['image-generator'] = 'idle';
    } catch (RuntimeException $error) {
        // An unavailable image route must not advertise idle image generation.
    }
    try {
        require_once __DIR__.'/includes/cloud-missions-v1.php';
        if (cloud_mission_ready_v1($pdoForAgent)) $specialistPresence['mission'] = 'idle';
    } catch (RuntimeException $error) {
        // Keep Chat available while the Mission runtime is unavailable.
    }
    if (personal_knowledge_available($user)) {
        try {
            require_once __DIR__.'/includes/coding-canvas-store-v1.php';
            require_once __DIR__.'/includes/coding-canvas-model-v1.php';
            if (vp3_coding_canvas_ready_v1($pdoForAgent) && shared_folders_v161_ready()
                && column_exists('knowledge_items','folder_id') && vp3_coding_canvas_model_state_v1($pdoForAgent,$user)['effective'] !== null) {
                $specialistPresence['coding'] = 'idle';
            }
        } catch (RuntimeException $error) {
            // The model and private storage checks are optional for Chat startup.
        }
    }
    if (user_has_role('admin',$user)) {
        try {
            require_once __DIR__.'/includes/agent-development-v1.php';
            if (vp3_dev_schema_ready_v1($pdoForAgent)) {
                $control = vp3_dev_control_v1($pdoForAgent,(int)$user['id']);
                $specialistPresence['development'] = $control['mode'] === 'off' ? 'paused' : 'idle';
            }
        } catch (RuntimeException $error) {
            // Development controls are unavailable to this page.
        }
    }
}

$cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-specialist-rail-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-specialist-rail-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/chat-specialist-rail-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-specialist-rail-v1.js'),0,12))).'"></script>'
    . '<script src="'.e(url('/chat-mobile-specialists-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-mobile-specialists-v1.js'),0,12))).'" defer></script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-canvas-media-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-canvas-media-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/call-image-followups-v1.css?v='.substr(hash_file('sha256',__DIR__.'/call-image-followups-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/call-image-followups-v1.js?v='.substr(hash_file('sha256',__DIR__.'/call-image-followups-v1.js'),0,12))).'"></script>'
    . '<script>window.VP3_CANVAS_MEDIA_V1='.json_encode(['endpoint'=>url('/api/chat-canvas-media-v1.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],'agentId'=>(int)($activeUserAgent['id']??0)],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).';</script>'
    . '<script src="'.e(url('/chat-canvas-media-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-canvas-media-v1.js'),0,12))).'"></script>';
require_once __DIR__.'/includes/fourbag-v33.php';
require_once __DIR__.'/includes/fitness-connection-v2.php';
require_once __DIR__.'/includes/connected-card-v1.php';
if ($pdoForAgent && vp3_connected_card_private_v1($user) && empty($activeUserAgent['is_profile_agent'])
    && !in_array($activeUserAgent['agent_role'] ?? '', ['platform_admin','profile'], true)) {
    $cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-connection-card-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-connection-card-v1.css'),0,12))).'">'
        . '<script src="'.e(url('/chat-connection-card-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-connection-card-v1.js'),0,12))).'" defer></script>';
    try {
        $fitnessGrant = vp3_fitness_grant_v2($pdoForAgent,(int)$user['id']);
        if ($fitnessGrant || isset(vp3_specialist_catalog_v1()['fitness'])) {
            $fitnessCard = [
                'endpoint'=>url('/api/fitness-chat-card-v1.php'), 'csrf'=>csrf_token(),
                'ownerId'=>(int)$user['id'], 'agentId'=>(int)($activeUserAgent['id']??0),
                'connected'=>!empty($fitnessGrant['linked']),
                'manageUrl'=>url('/connections.php?app=fitness#connections-app-fitness'),
                'reportsUrl'=>url('/fitness-specialist.php'), 'fitnessUrl'=>'https://fitness.vp3.me/',
            ];
            $cognitiveCardsRuntime .= '<script>window.VP3_FITNESS_CARD_V1='.json_encode($fitnessCard,
                JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR).';</script>'
                . '<link rel="stylesheet" href="'.e(url('/chat-fitness-card-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-fitness-card-v1.css'),0,12))).'">'
                . '<script src="'.e(url('/chat-fitness-card-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-fitness-card-v1.js'),0,12))).'" defer></script>';
        }
    } catch (Throwable) {
        // A Fitness outage must not delay private Chat or block another connection.
    }
    try {
        $fourbagConfig = [
            'endpoint'=>url('/api/fourbag-player-v1.php'), 'csrf'=>csrf_token(),
            'ownerId'=>(int)$user['id'], 'agentId'=>(int)($activeUserAgent['id']??0),
            'connected'=>(vp3_fb33_row($pdoForAgent,(int)$user['id'])['link_state']??'')==='linked',
            'manageUrl'=>url('/connections.php?app=fourbag#connections-app-fourbag'),
            'fourbagUrl'=>vp3_fb33_origin().'/connect.php#agent',
        ];
        $cognitiveCardsRuntime .= '<script>window.VP3_FOURBAG_V1='.json_encode($fourbagConfig,
            JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR).';</script>'
            . '<link rel="stylesheet" href="'.e(url('/chat-fourbag-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-fourbag-v1.css'),0,12))).'">'
            . '<script src="'.e(url('/chat-fourbag-character-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-fourbag-character-v1.js'),0,12))).'" defer></script>'
            . '<script src="'.e(url('/chat-fourbag-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-fourbag-v1.js'),0,12))).'" defer></script>';
    } catch (Throwable) {
        // A missing or unavailable connection must not prevent private Chat from opening.
    }
}
require_once __DIR__.'/includes/hardware-builds-chat-v1.php';
$cognitiveCardsRuntime .= vp3_hardware_chat_runtime_v1($user,(int)($activeUserAgent['id']??0),(string)$workingAttentionBinding);
require_once __DIR__.'/includes/hardware-store-chat-v1.php';
$cognitiveCardsRuntime .= vp3_hardware_store_chat_runtime_v1($user,(int)($activeUserAgent['id']??0),(string)$workingAttentionBinding);
require_once __DIR__.'/includes/hardware-owned-chat-v1.php';
$cognitiveCardsRuntime .= vp3_hardware_owned_chat_runtime_v1($user,(int)($activeUserAgent['id']??0),(string)$workingAttentionBinding);
$cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-source-commands-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-source-commands-v1.css'),0,12))).'">'
    . '<script>window.VP3_CHAT_SOURCES_V1='.json_encode([
        'endpoint'=>url('/api/chat-sources-v1.php'),'csrf'=>csrf_token(),'ownerKey'=>(string)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0),'workingAttentionBinding'=>$workingAttentionBinding,
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/chat-source-commands-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-source-commands-v1.js'),0,12))).'" defer></script>';
$cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-github-watches-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-github-watches-v1.css'),0,12))).'">'
    . '<script>window.VP3_CHAT_GITHUB_WATCHES_V1='.json_encode([
        'releasesEndpoint'=>url('/api/github-releases-v1.php'),'coordinationEndpoint'=>url('/api/github-release-coordination-v1.php'),'can_verify_installation'=>user_has_role('admin',$user,true)&&has_permission('admin.access',$user,true),'endpoint'=>url('/api/chat-github-watches-v1.php'),'workspaceUrl'=>url('/github-workspace.php'),
        'csrf'=>csrf_token(),'ownerKey'=>(string)$user['id'],'agentId'=>(int)($activeUserAgent['id']??0),
        'workingAttentionBinding'=>$workingAttentionBinding,
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/chat-github-watches-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-github-watches-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/github-release-coordination-v1.js?v='.substr(hash_file('sha256',__DIR__.'/github-release-coordination-v1.js'),0,12))).'" defer></script>'
    . '<link rel="stylesheet" href="'.e(url('/github-releases-v1.css')).'"><script src="'.e(url('/github-releases-v1.js?v='.substr(hash_file('sha256',__DIR__.'/github-releases-v1.js'),0,12))).'" defer></script>';
$cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-image-composer-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-image-composer-v1.css'),0,12))).'">'
    . '<script>window.VP3_IMAGE_COMPOSER_V1='.json_encode([
        'endpoint'=>url('/api/chat-canvas-media-v1.php'),
        'uploadEndpoint'=>url('/api/media-library-v86.php'),
        'mediaFileEndpoint'=>url('/media-library-file-v86.php'),
        'csrf'=>csrf_token(),'ownerKey'=>(string)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0),'workingAttentionBinding'=>$workingAttentionBinding,
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/chat-image-composer-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-image-composer-v1.js'),0,12))).'"></script>'
    . '<script src="'.e(url('/chat-campaign-test.js?v='.substr(hash_file('sha256',__DIR__.'/chat-campaign-test.js'),0,12))).'"></script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-try-on.css?v='.substr(hash_file('sha256',__DIR__.'/chat-try-on.css'),0,12))).'"><script src="'.e(url('/chat-try-on.js?v='.substr(hash_file('sha256',__DIR__.'/chat-try-on.js'),0,12))).'"></script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-image-studio-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-image-studio-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/agent-image-concept-controls.js?v='.substr(hash_file('sha256',__DIR__.'/agent-image-concept-controls.js'),0,12))).'"></script>'
    . '<script>window.VP3_IMAGE_STUDIO_V1='.json_encode([
        'endpoint'=>url('/api/chat-image-studio-v1.php'),
        'csrf'=>csrf_token(),'ownerKey'=>(string)$user['id'],
        'agentId'=>(int)($activeUserAgent['id']??0),'workingAttentionBinding'=>$workingAttentionBinding,
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/chat-image-studio-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-image-studio-v1.js'),0,12))).'"></script>';
$mediaResearchTimezone = $pdoForAgent && function_exists('user_calendar_default_timezone_v1300')
    ? user_calendar_default_timezone_v1300($pdoForAgent, $user) : 'UTC';
$cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-media-research-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-media-research-v1.css'),0,12))).'">'
    . '<script>window.VP3_MEDIA_RESEARCH_V1='.json_encode([
        'endpoint'=>url('/api/media-research-v1.php'),
        'reminderEndpoint'=>url('/api/media-research-reminder-v1.php'),
        'ownerKey'=>(string)$user['id'], 'agentId'=>(int)($activeUserAgent['id']??0),
        'csrfToken'=>csrf_token(), 'workingAttentionBinding'=>$workingAttentionBinding,
        'timezone'=>$mediaResearchTimezone,
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/chat-media-research-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-media-research-v1.js'),0,12))).'" defer></script>';
if ($pdoForAgent && agent_brain_schema_ready() && has_permission('account.access',$user)
    && personal_capability_has_v242('agent_brain.access',$user) && personal_knowledge_available($user)) {
    $specialistPresence['research'] = 'idle';
    $cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-research-specialist-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-research-specialist-v1.css'),0,12))).'">'
        . '<script>window.VP3_CHAT_RESEARCH_SPECIALIST_V1='.json_encode([
            'endpoint'=>url('/api/initiative-research-status-v1.php'),
            'ownerKey'=>(string)$user['id'],
            'agentId'=>(int)($activeUserAgent['id']??0),
        ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).';</script>'
        . '<script src="'.e(url('/chat-research-specialist-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-research-specialist-v1.js'),0,12))).'" defer></script>';
}
$cognitiveCardsRuntime .= '<script>window.VP3_CHAT_SPECIALIST_PRESENCE='.json_encode([
    'owner_user_id'=>(int)$user['id'], 'agent_id'=>(int)($activeUserAgent['id']??0), 'states'=>$specialistPresence,
    'phoneTrackingUrl'=>url('/phone-tracking.php'),
],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';</script>';
$initiativeWorkbenchRuntime = ($profileWorkspaceRuntime === ''
    ? '<script data-vp3-period-tools-only src="'.e(url('/profile-specialist-workspace-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-specialist-workspace-v1.js'),0,12))).'" defer></script>' : '')
    . '<link rel="stylesheet" href="'.e(url('/media-library-picker-v1.css?v='.substr(hash_file('sha256',__DIR__.'/media-library-picker-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/chat-media-commands-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-media-commands-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/chat-initiative-workbench-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-initiative-workbench-v1.css'),0,12))).'">'
    . '<script>window.VP3_INITIATIVE_WORKBENCH='.json_encode([
        'endpoint'=>url('/api/initiative-workbench-v1.php'),'csrf'=>csrf_token(),
        'mediaEndpoint'=>url('/api/media-library-v86.php'),
        'followthroughEndpoint'=>url('/api/marketing-followthrough-v1.php'),
        'ownerKey'=>(string)$user['id'],'agentId'=>(int)($activeUserAgent['id']??0),
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/media-library-picker-v1.js?v='.substr(hash_file('sha256',__DIR__.'/media-library-picker-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-marketing-creative-render-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-creative-render-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-marketing-canvas-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-canvas-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-initiative-workbench-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-initiative-workbench-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-marketing-followthrough-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-followthrough-v1.js'),0,12))).'" defer></script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-marketing-workspace-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-workspace-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/chat-marketing-workspace-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-workspace-v1.js'),0,12))).'" defer></script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-marketing-editor-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-editor-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/chat-marketing-editor-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-editor-v1.js'),0,12))).'" defer></script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-marketing-canvas-link-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-canvas-link-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/chat-marketing-canvas-link-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-canvas-link-v1.js'),0,12))).'" defer></script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-marketing-product-media-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-product-media-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/chat-marketing-product-media-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-product-media-v1.js'),0,12))).'" defer></script>'
    . '<link rel="stylesheet" href="'.e(url('/chat-marketing-activation-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-activation-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/chat-marketing-activation-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-marketing-activation-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-media-commands-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-media-commands-v1.js'),0,12))).'" defer></script>';
require_once __DIR__.'/includes/production-email-view-v1.php';
$initiativeWorkbenchRuntime .= vp3_production_email_runtime_v1($user,$workingAttentionBinding);
$initiativeWorkbenchRuntime .= '<link rel="stylesheet" href="'.e(url('/production-video-v1.css?v='.substr(hash_file('sha256',__DIR__.'/production-video-v1.css'),0,12))).'">'
    . '<script src="'.e(url('/production-video-v1.js?v='.substr(hash_file('sha256',__DIR__.'/production-video-v1.js'),0,12))).'" defer></script>';
$initiativeWorkbenchRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-email-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-email-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/email-writing-preferences-v1.css?v='.substr(hash_file('sha256',__DIR__.'/email-writing-preferences-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/chat-email-composer-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-email-composer-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/chat-email-followthrough-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-email-followthrough-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/gmail-documents-v1.css?v='.substr(hash_file('sha256',__DIR__.'/gmail-documents-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/gmail-email-display-v1.css?v='.substr(hash_file('sha256',__DIR__.'/gmail-email-display-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/gmail-email-capture-v1.css?v='.substr(hash_file('sha256',__DIR__.'/gmail-email-capture-v1.css'),0,12))).'">'
    . '<link rel="stylesheet" href="'.e(url('/chat-gmail-capture-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-gmail-capture-v1.css'),0,12))).'">'
    . '<script>window.VP3_CHAT_EMAIL_V1='.json_encode([
        'endpoint'=>url('/api/chat-email-v1.php'),'csrf'=>csrf_token(),
        'captureEndpoint'=>url('/api/gmail-email-capture-v1.php'),
        'connectionsUrl'=>url('/connections.php'),
        'mediaLibraryEndpoint'=>url('/api/media-library-v86.php'),
        'imageEndpoint'=>url('/api/media-library-image-v1.php'),
        'githubWorkflow'=>['endpoint'=>url('/connection-gmail-github.php')],
        'ownerKey'=>(string)$user['id'],'agentId'=>(int)($activeUserAgent['id']??0),
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/gmail-documents-v1.js?v='.substr(hash_file('sha256',__DIR__.'/gmail-documents-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/gmail-email-capture-v1.js?v='.substr(hash_file('sha256',__DIR__.'/gmail-email-capture-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/gmail-email-display-v1.js?v='.substr(hash_file('sha256',__DIR__.'/gmail-email-display-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/phone-draft-review-v1.js?v='.substr(hash_file('sha256',__DIR__.'/phone-draft-review-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-email-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-email-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-email-followthrough-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-email-followthrough-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-gmail-capture-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-gmail-capture-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/email-writing-preferences-v1.js?v='.substr(hash_file('sha256',__DIR__.'/email-writing-preferences-v1.js'),0,12))).'" defer></script>'
    . '<script src="'.e(url('/chat-email-composer-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-email-composer-v1.js'),0,12))).'" defer></script>';
if (has_permission('account.access',$user)) {
    $initiativeWorkbenchRuntime .= '<script>window.VP3_GMAIL_INBOX_INITIAL_V1='.json_encode([
        'endpoint'=>url('/api/gmail-inbox-initial-v1.php'),'csrf'=>csrf_token(),
        'ownerKey'=>(string)$user['id'],'agentId'=>(int)($activeUserAgent['id']??0),
        'connectionsUrl'=>url('/connections.php?app=gmail#gmail-inbox-review'),'chatUrl'=>url('/chat.php'),
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/gmail-inbox-initial-v1.js?v='.substr(hash_file('sha256',__DIR__.'/gmail-inbox-initial-v1.js'),0,12))).'" defer></script>';
}
if (user_has_role('admin',$user)) {
    $initiativeWorkbenchRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-agent-development-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-agent-development-v1.css'),0,12))).'">'
        . '<script>window.VP3_CHAT_DEVELOPMENT_V1='.json_encode([
            'endpoint'=>url('/api/agent-development-chat-v1.php'), 'csrf'=>csrf_token(),
            'ownerKey'=>(string)$user['id'], 'agentId'=>(int)($activeUserAgent['id']??0),
            'revisionsUrl'=>url('/admin/agent-development.php'),
        ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
        . '<script src="'.e(url('/chat-agent-development-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-agent-development-v1.js'),0,12))).'" defer></script>';
}
$initiativeWorkbenchRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-message-unread-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-message-unread-v1.css'),0,12))).'">'
    . '<script>window.VP3_CHAT_MESSAGE_UNREAD_V1='.json_encode([
        'endpoint'=>url('/api/agent-chat-read-v1.php'),
    ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/chat-message-unread-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-message-unread-v1.js'),0,12))).'" defer></script>';
$cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-task-notes-v1.css?v=20261102-shortcut-free')).'">'
    . '<script>window.VP3_TASK_NOTES_V1='.json_encode(['endpoint'=>url('/api/task-notes-v1.php'),'csrf'=>csrf_token(),'userId'=>(int)$user['id'],'agentId'=>(int)($activeUserAgent['id']??0)],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).';</script>'
    . '<script src="'.e(url('/chat-task-notes-v1.js?v=voice-managed-lists-v2')).'"></script>';

$cognitiveCardsRuntime .= '<link rel="stylesheet" href="'.e(url('/chat-screen-insights-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-screen-insights-v1.css'),0,12))).'">'
    . '<script>window.VP3_SCREEN_INSIGHTS='.json_encode(['endpoint'=>url('/api/agent-screen-insights-v1.php'),'ownerKey'=>(string)$user['id'],'agentId'=>(int)($activeUserAgent['id']??0),'csrf'=>csrf_token()],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
    . '<script src="'.e(url('/chat-screen-insights-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-screen-insights-v1.js'),0,12))).'"></script>';

$cognitiveOrchestrationRuntime = '<script data-cognitive-orchestration-config>window.VP3_COGNITIVE_ORCHESTRATION_V560='
    . json_encode([
        'endpoint'=>url('/api/cognitive-orchestration-v560.php'),
        'csrf'=>csrf_token(),
        'agentId'=>(int)($activeUserAgent['id'] ?? 0),
        'build'=>$cognitiveOrchestrationBuild,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    . ';</script>'
    . '<script data-cognitive-orchestration-v560 src="' . e(url('/chat-cognitive-orchestration-v560.js?v=' . $cognitiveOrchestrationBuild)) . '"></script>';

require_once __DIR__.'/includes/agent-specialist-catalog-v1.php';
$cognitivePresentationPre = '<link rel="stylesheet" data-cognitive-presentation-v510 href="' . e(url('/chat-cognitive-presentation-v510.css?v=' . $cognitivePresentationAssetBuild)) . '">'
    . '<script data-cognitive-presentation-config>window.VP3_COGNITIVE_PRESENTATION_V510='
    . json_encode([
        'endpoint'=>url('/api/cognitive-presentation-v510.php'),
        'cloudProcesses'=>method_exists('Vp3CloudProcessV1','report')?Vp3CloudProcessV1::report(true):null,
        'csrf'=>csrf_token(),
        'agentId'=>(int)($activeUserAgent['id'] ?? 0),
        'workingAttentionBinding'=>$workingAttentionBinding,
        'specialistLabels'=>array_column(vp3_specialist_catalog_v1(),'label','id'),
        'tests'=>['url'=>url('/api/ddd-tests-v10.php'),
            'module'=>url('/chat-ddd-tests-v10.js?v='.$cognitivePresentationAssetBuild),
            'style'=>url('/chat-ddd-tests-v10.css?v='.$cognitivePresentationAssetBuild),
            'saved'=>defined('STONEFELLOW_ROOT')&&is_file(STONEFELLOW_ROOT.'/private/runtime-v125/ddd-tests-v10/owner-'.(int)$user['id'].'.json')],
        'debugCanvas'=>url('/chat-ddd-live-v1.js?v=' . $cognitivePresentationAssetBuild),
        'connections'=>['owner'=>(int)$user['id'],'url'=>url('/api/ddd-connections-v1.php'),
            'inventory'=>url('/api/homeserver-model-inventory-v1.php')],
        'debugKeySettings'=>[
            'account'=>url('/settings-ai-providers.php'),
            'installation'=>has_permission('ai.manage',$user)?url('/admin/ai.php'):null,
        ],
        'greetingPreview'=>($_GET['greeting_preview']??'')==='1',
        'liveContext'=>true,
        'initiativeRuntime'=>true,
        'pollSeconds'=>30,
        'ownsAttention'=>true,
        'ownsBrainPresentation'=>true,
        'build'=>$cognitivePresentationBuild,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    . ';</script>';
$cognitivePresentationPost = '<script data-initiative-voice-v1 src="' . e(url('/chat-initiative-voice-v1.js?v=' . substr(hash_file('sha256',__DIR__.'/chat-initiative-voice-v1.js'),0,12))) . '"></script>'
    . '<script data-cognitive-presentation-v510 src="' . e(url('/chat-cognitive-presentation-v510.js?v=' . $cognitivePresentationAssetBuild)) . '"></script>'
    . '<script defer src="' . e(url('/chat-model-picker-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-model-picker-v1.js'),0,12))) . '"></script>';

require_once __DIR__.'/includes/cloud-mission-routing-v1.php';
$agentTeamsA3Build = 'agent-teams-' . substr(hash('sha256', (string)hash_file('sha256', __DIR__.'/chat-agent-teams-a3.js') . (string)hash_file('sha256', __DIR__.'/chat-agent-teams-a3.css')), 0, 12);
$agentTeamsA3Runtime = '<link rel="stylesheet" data-agent-teams-a3 href="' . e(url('/chat-agent-teams-a3.css?v=' . $agentTeamsA3Build)) . '">'
    . '<script data-agent-teams-config-a3>window.VP3_AGENT_TEAMS_A3='
    . json_encode(['endpoint'=>url('/api/agent-missions-cloud-v1.php'), 'csrf'=>csrf_token(), 'version'=>'A3', 'cloudMissionCommand'=>VP3_CLOUD_MISSION_COMMAND_V1, 'knowledgeUrl'=>url('/knowledge.php'), 'openSourceCatalog'=>(($_GET['mission_sources']??'')==='1')], JSON_UNESCAPED_SLASHES)
    . ';</script>'
    . '<script data-agent-teams-a3 src="' . e(url('/chat-agent-teams-a3.js?v=' . $agentTeamsA3Build)) . '" defer></script>'
    . '<script>window.VP3_CHAT_RESEARCH={endpoint:' . json_encode(url('/api/chat-browser-research-v1.php'),JSON_UNESCAPED_SLASHES) . ',csrf:' . json_encode(csrf_token()) . '};</script>'
    . '<link rel="stylesheet" href="' . e(url('/chat-browser-research-v1.css?v=research-phase2')) . '">'
    . '<script src="' . e(url('/chat-browser-research-v1.js?v=' . substr(hash_file('sha256', __DIR__ . '/chat-browser-research-v1.js'), 0, 12))) . '" defer></script>'
    . '<script>window.VP3_PROJECT_KNOWLEDGE={endpoint:' . json_encode(url('/api/project-knowledge-r5.php')) . ',csrf:' . json_encode(csrf_token()) . '};</script>'
    . '<script src="' . e(url('/project-knowledge-r5.js?v=r5')) . '" defer></script>'
    . '<script src="' . e(url('/project-knowledge-r6.js?v=r6-context-ownership-20261017')) . '" defer></script>'
    . '<script src="' . e(url('/project-knowledge-r7.js?v=r7')) . '" defer></script>'
    . '<script src="' . e(url('/knowledge-actions-r8.js?v=r9-action-result-ownership-20261018')) . '" defer></script>';

$browserContextRuntime = '<link rel="stylesheet" data-browser-context-v2130 href="' . e(url('/chat-browser-context-v2130.css?v=' . $browserContextBuild)) . '">'
    . '<script data-browser-context-v2130 src="' . e(url('/chat-browser-context-v2130.js?v=' . $browserContextBuild)) . '"></script>';

$topOfMindBuild=substr(hash('sha256',hash_file('sha256',__DIR__.'/agent-top-of-mind-v1.js').hash_file('sha256',__DIR__.'/agent-top-of-mind-v1.css')),0,12);
$discoveryBuild=substr(hash('sha256',hash_file('sha256',__DIR__.'/agent-discovery-v1.js').hash_file('sha256',__DIR__.'/agent-discovery-v1.css')),0,12);
$educationBuild=substr(hash('sha256',hash_file('sha256',__DIR__.'/agent-education-v1.js').hash_file('sha256',__DIR__.'/agent-education-v1.css')),0,12);
$notificationDrawerRuntime = '<link rel="stylesheet" href="' . e(url('/agent-top-of-mind-v1.css?v='.$topOfMindBuild)) . '">'
    . '<link rel="stylesheet" href="' . e(url('/agent-discovery-v1.css?v='.$discoveryBuild)) . '">'
    . '<script src="' . e(url('/agent-discovery-v1.js?v='.$discoveryBuild)) . '" defer></script>'
    . '<link rel="stylesheet" href="' . e(url('/agent-education-v1.css?v='.$educationBuild)) . '">'
    . '<script src="' . e(url('/agent-education-v1.js?v='.$educationBuild)) . '" defer></script>'
    . '<script src="' . e(url('/agent-top-of-mind-v1.js?v='.$topOfMindBuild)) . '" defer></script>'
    . '<link rel="stylesheet" data-chat-notification-drawer href="' . e(url('/chat-notifications-drawer-v240.css?v=' . $notificationDrawerAssetBuild)) . '">'
    . '<link rel="stylesheet" data-profile-attention-pa4b href="' . e(url('/profile-attention-pa4b.css?v=' . substr(hash_file('sha256',__DIR__.'/profile-attention-pa4b.css'),0,12))) . '">'
    . '<link rel="stylesheet" data-brain-learning-history-v317 href="' . e(url('/chat-brain-learning-history-v317.css?v=' . $brainLearningBuild)) . '">'
    . '<script>window.PROFILE_ATTENTION_PA4B_CONFIG=' . json_encode([
        'endpoint'=>url('/api/chat-notifications-brain-v240.php'),
        'csrfToken'=>csrf_token(),
    ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>'
    . '<script data-profile-attention-pa4b src="' . e(url('/profile-attention-pa4b.js?v=' . substr(hash_file('sha256',__DIR__.'/profile-attention-pa4b.js'),0,12))) . '"></script>'
    . '<script data-chat-notification-drawer-config>window.STONEFELLOW_NOTIFICATION_DRAWER='
    . json_encode([
        'endpoint'=>url('/api/chat-notifications-brain-v240.php'),
        'topOfMindEndpoint'=>url('/api/agent-top-of-mind-v1.php'),
        'discoveryEndpoint'=>url('/api/agent-discovery-v1.php'),
        'csrf'=>csrf_token(),
        'build'=>$notificationDrawerBuild,
        'agentVoiceEnabled'=>member_agent_voice_enabled($user),
        'agentId'=>(int)($activeUserAgent['id'] ?? 0),
        'mainPush'=>vp3_participant_scope_v1()===null,
        'userId'=>(int)$user['id'],
        'workingAttentionBinding'=>$workingAttentionBinding,
        'contextBuild'=>$cognitiveContextBuild,
        'turnBuild'=>$cognitiveTurnBuild,
        'continuityBuild'=>$cognitiveContinuityBuild,
        'followthroughBuild'=>$cognitiveFollowthroughBuild,
        'supervisionBuild'=>$cognitiveSupervisionBuild,
        'autonomyBuild'=>$cognitiveAutonomyBuild,
        'portfolioBuild'=>$cognitivePortfolioBuild,
        'forecastBuild'=>$cognitiveForecastBuild,
        'optimizationBuild'=>$cognitiveOptimizationBuild,
        'resourceBudgetBuild'=>$cognitiveResourceBudgetBuild,
        'replanningBuild'=>$cognitiveReplanningBuild,
        'commitmentProtectionBuild'=>$cognitiveCommitmentProtectionBuild,
        'economicsBuild'=>$cognitiveEconomicsBuild,
        'budgetGovernanceBuild'=>$cognitiveBudgetGovernanceBuild,
        'valueRoiBuild'=>$cognitiveValueRoiBuild,
        'decisionCalibrationBuild'=>$cognitiveDecisionCalibrationBuild,
        'currentStateBuild'=>$cognitiveCurrentStateBuild,
        'learningEndpoint'=>url('/api/agent-learning-history-v317.php'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    . ';</script>'
    . '<script src="'.e(url('/main-feed-push-v1.js?v='.substr(hash_file('sha256',__DIR__.'/main-feed-push-v1.js'),0,12))).'"></script>'
    . '<script data-chat-notification-drawer src="' . e(url('/chat-notifications-drawer-v240.js?v=' . $notificationDrawerAssetBuild)) . '"></script>'
    . '<script data-brain-learning-history-v317 src="' . e(url('/chat-brain-learning-history-v317.js?v=' . $brainLearningBuild)) . '"></script>';

$rewardTrayRuntime = function_exists('campaigns_rewards_v110_schema_ready')
    ? '<link rel="stylesheet" data-reward-tray-v110 href="' . e(url('/reward-tray-v110.css?v=113-header-row')) . '">'
        . '<script data-reward-tray-config-v110>window.VP3_REWARD_TRAY_V110={endpoint:'
        . json_encode(url('/api/reward-tray-v110.php'),JSON_UNESCAPED_SLASHES)
        . ',csrf:' . json_encode(csrf_token(),JSON_UNESCAPED_SLASHES)
        . ',routes:' . json_encode([
            'inbox'=>url('/reward-inbox.php'),
            'considering'=>url('/reward-considering.php'),
            'sent'=>url('/reward-sent.php'),
            'claimed'=>url('/reward-claimed.php'),
        ],JSON_UNESCAPED_SLASHES)
        . '};</script>'
        . '<script data-reward-qr-v110 src="' . e(url('/reward-qr-v110.js?v=113')) . '"></script>'
        . '<script data-reward-tray-v110 src="' . e(url('/reward-tray-v110.js?v=113-header-row-offers')) . '"></script>'
    : '';

$runtime = $headerUiRuntime
         . $agentIntelligenceRuntime
         . $mediaOverlayRuntime
         . $hardening
         . $composerControls
         . '<link rel="stylesheet" href="' . e(url('/chat-tools.css?v=' . substr(hash_file('sha256', __DIR__ . '/chat-tools.css'), 0, 12))) . '">'
         . '<script src="' . e(url('/chat-tools.js?v=' . substr(hash_file('sha256', __DIR__.'/chat-tools.js'), 0, 12))) . '"></script>'
         . ((has_permission('account.access',$user) && vp3_participant_scope_v1() === null)
             ? '<script defer src="'.e(url('/chat-phone-projects-v1.js?v='.substr(hash_file('sha256',__DIR__.'/chat-phone-projects-v1.js'),0,12))).'"></script>'
                 .'<script defer src="'.e(url('/chat-phone-tools.js?v='.substr(hash_file('sha256',__DIR__.'/chat-phone-tools.js'),0,12))).'"'
                 .' data-health="'.e(url('/phone-push-owner-v1.js?v='.substr(hash_file('sha256',__DIR__.'/phone-push-owner-v1.js'),0,12))).'"'
                 .' data-history="'.e(url('/phone-push-history-v1.js?v='.substr(hash_file('sha256',__DIR__.'/phone-push-history-v1.js'),0,12))).'"></script>' : '')
         . '<script src="' . e(url('/chat-soundcheck.js?v=' . substr(hash_file('sha256', __DIR__ . '/chat-soundcheck.js'), 0, 12))) . '"></script>'
         . '<script>window.VP3_CONNECTED_GELATO_V1=' . json_encode([
             'endpoint'=>url('/api/connected-gelato-v1.php'),
             'operationsEndpoint'=>url('/api/stoneward-operations-v1.php'),
             'csrf'=>csrf_token(),
             'ownerUserId'=>(int)$user['id'],
             'knowledgeUrl'=>url('/knowledge.php'),
             'foodMonsterIcon'=>url('/assets/foodmonster-app-icon-v1.webp'),
         ], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) . ';</script>'
         . '<script src="' . e(url('/chat-connected-sites-v1.js?v=' . substr(hash_file('sha256', __DIR__ . '/chat-connected-sites-v1.js'), 0, 12))) . '"></script>'
         . '<script src="' . e(url('/phone-camera-ice-v1.js?v='.substr(hash_file('sha256',__DIR__.'/phone-camera-ice-v1.js'),0,12))) . '"></script>'
         . '<script src="' . e(url('/phone-camera-receiver-v1.js?v=' . substr(hash_file('sha256', __DIR__ . '/phone-camera-receiver-v1.js'),0,12))) . '"></script>'
         . '<link rel="stylesheet" href="' . e(url('/phone-camera-chat-preview-v1.css?v=' . substr(hash_file('sha256', __DIR__ . '/phone-camera-chat-preview-v1.css'),0,12))) . '">'
         . '<script src="' . e(url('/phone-recording-chat-owner-v1.js?v=' . substr(hash_file('sha256', __DIR__ . '/phone-recording-chat-owner-v1.js'),0,12))) . '"></script>'
         . '<script data-camera-endpoint="' . e(url('/api/phone-camera-v1.php')) . '" src="' . e(url('/phone-camera-chat-preview-v1.js?v=' . substr(hash_file('sha256', __DIR__ . '/phone-camera-chat-preview-v1.js'),0,12))) . '"></script>'
         . '<script src="' . e(url('/phone-camera-holder-v1.js?v='.substr(hash_file('sha256',__DIR__.'/phone-camera-holder-v1.js'),0,12))) . '"></script>'
         . '<script src="' . e(url('/phone-camera-chat-holder-v1.js?v='.substr(hash_file('sha256',__DIR__.'/phone-camera-chat-holder-v1.js'),0,12))) . '"></script>'
         . $recordingLibraryRuntime
         . $chatSettingsRuntime
         . '<script data-agent-updates-autodismiss-v173 data-agent-overlay-build="' . e($agentOverlayBuild) . '" src="' . e(url('/chat-agent-updates-autodismiss-v173.js?v=' . $agentOverlayBuild)) . '"></script>'
         . $voiceConfig
         . '<script src="' . e(url('/voice-lease-v122.js?v=interactive-capture-native-receiver-20261023')) . '"></script>'
         . '<script data-premium-voice-v142 data-premium-audio-unlock="v147" src="' . e(url('/premium-voice-v117.js?v=' . $premiumVoiceBuild)) . '"></script>'
         . '<script data-agent-context-v142 src="' . e(url('/agent-context-v131.js?v=' . substr(hash_file('sha256',__DIR__.'/agent-context-v131.js'),0,16))) . '"></script>'
         . '<script data-chat-voice data-chat-echo-guard="canonical" data-chat-streaming="enabled" data-chat-processed-input="enabled" data-chat-barge="speech-recognition" data-chat-turn-pause="1800" data-chat-lifecycle="canonical" src="' . e(url('/chat-voice.js?v=' . $voiceCacheBuild . '&capture=interactive-listening-section2-20261003')) . '"></script>'
         . $agentIdentityRuntime
         . $profileWorkspaceRuntime
         . $profileActivityRuntime
         . $profileCallsRuntime
         . $profileDoorbellRuntime
         . $profileSpeechRuntime
         . $browserContextRuntime
         . $agentTeamsA3Runtime
         . $cognitivePresentationPre
         . $notificationDrawerRuntime
         . $cognitiveCardsRuntime
         . $initiativeWorkbenchRuntime
         . $cognitiveOrchestrationRuntime
         . $cognitivePresentationPost
         . '<script data-team-chat-admin-v109 data-team-chat-admin-build="' . e($teamChatAdminBuild) . '" src="' . e(url('/team-chat-admin-v109.js?v=' . $teamChatAdminBuild)) . '"></script>'
         . $railLayout
         . $rewardTrayRuntime
         . '<span data-stonefellow-build="' . e($runtimeBuild) . '" data-chat-controls-build="' . e($controlBuild) . '" data-premium-voice-build="' . e($premiumVoiceBuild) . '" data-chat-voice-build="' . e($voiceAssetBuild) . '" data-chat-voice-feature-build="' . e($voiceCacheBuild) . '" data-recording-ui-build="' . e($recordingUiBuild) . '" data-recording-persistence-build="' . e($recordingPersistenceBuild) . '" data-transcription-canvas-build="' . e($transcriptionCanvasBuild) . '" data-team-chat-admin-build="' . e($teamChatAdminBuild) . '" data-chat-media-overlay-build="' . e($mediaOverlayBuild) . '" data-agent-overlay-build="' . e($agentOverlayBuild) . '" data-user-agent-build="' . e($agentIdentityBuild) . '" data-chat-settings-build="' . e($chatSettingsBuild) . '" data-notification-drawer-build="' . e($notificationDrawerBuild) . '" data-agent-activity-build="' . e($activityBuild) . '" data-brain-learning-build="' . e($brainLearningBuild) . '" data-agent-intelligence-build="' . e($agentIntelligenceBuild) . '" data-cognitive-cards-build="' . e($cognitiveCardsBuild) . '" data-cognitive-learning-build="' . e($cognitiveLearningBuild) . '" data-cognitive-planning-build="' . e($cognitivePlanningBuild) . '" data-cognitive-orchestration-build="' . e($cognitiveOrchestrationBuild) . '" data-cognitive-memory-build="' . e($cognitiveMemoryBuild) . '" data-cognitive-context-build="' . e($cognitiveContextBuild) . '" data-cognitive-turn-build="' . e($cognitiveTurnBuild) . '" data-cognitive-continuity-build="' . e($cognitiveContinuityBuild) . '" data-cognitive-followthrough-build="' . e($cognitiveFollowthroughBuild) . '" data-cognitive-supervision-build="' . e($cognitiveSupervisionBuild) . '" data-cognitive-autonomy-build="' . e($cognitiveAutonomyBuild) . '" data-cognitive-portfolio-build="' . e($cognitivePortfolioBuild) . '" data-cognitive-forecast-build="' . e($cognitiveForecastBuild) . '" data-cognitive-optimization-build="' . e($cognitiveOptimizationBuild) . '" data-cognitive-resource-budget-build="' . e($cognitiveResourceBudgetBuild) . '" data-cognitive-replanning-build="' . e($cognitiveReplanningBuild) . '" data-cognitive-commitment-protection-build="' . e($cognitiveCommitmentProtectionBuild) . '" data-cognitive-economics-build="' . e($cognitiveEconomicsBuild) . '" data-cognitive-budget-governance-build="' . e($cognitiveBudgetGovernanceBuild) . '" data-cognitive-value-roi-build="' . e($cognitiveValueRoiBuild) . '" data-cognitive-decision-calibration-build="' . e($cognitiveDecisionCalibrationBuild) . '" data-cognitive-current-state-build="' . e($cognitiveCurrentStateBuild) . '" data-browser-context-build="' . e($browserContextBuild) . '" hidden></span>';

$runtime .= vp3_phone_workspace_runtime_v1($user,(int)($activeUserAgent['id']??0),(int)$agentInitialConversationId);
$html = str_replace('</body>', $runtime . '</body>', $html);
if(is_file(__DIR__.'/includes/chat-fast-open-v1.php')){
    require_once __DIR__.'/includes/chat-fast-open-v1.php';
    $html=vp3_chat_fast_open_v1($html);
    if(!$_GET&&$agentFeatureReady&&$mainFeedConversationId>0&&$agentInitialConversationId===$mainFeedConversationId
        &&function_exists('vp3_chat_early_feed_v1')&&vp3_participant_scope_v1()===null){
        $html=vp3_chat_early_feed_v1($html,$chatApiEndpoint,(int)$user['id'],(int)($activeUserAgent['id']??0),
            $mainFeedConversationId,(string)$workingAttentionBinding,csrf_token());
    }
    $end=strrpos($html,'</body>');
    if($end!==false && function_exists('vp3_chat_ddd_assets_v1')){
        $html=substr_replace($html,vp3_chat_ddd_assets_v1(),$end,0);
    }
}
if (!headers_sent()) {
    // Optional trusted FastCGI parameter in epoch seconds, never an HTTP header.
    $accepted=(float)($_SERVER['VP3_SERVER_ACCEPTED_AT']??0);
    $requestAt=(float)($_SERVER['REQUEST_TIME_FLOAT']??0);
    if($requestAt>0&&$chatPhpEntry>=$requestAt){
        header(sprintf('Server-Timing: vp3_entry;dur=%.1F',($chatPhpEntry-$requestAt)*1000),false);
        if($accepted>0&&$accepted<=$requestAt&&$requestAt-$accepted<3600)
            header(sprintf('Server-Timing: vp3_queue;dur=%.1F',($requestAt-$accepted)*1000),false);
    }
    header(sprintf('Server-Timing: chat_shell;dur=%.1F, chat_assembly;dur=%.1F',
        ($chatShellRendered-$chatRequestStarted)/1e6, (hrtime(true)-$chatShellRendered)/1e6), false);
}
echo $html;
