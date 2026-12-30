<?php
declare(strict_types=1);
$orbUser=current_user();
if ($orbUser) require_once __DIR__.'/browser-usage-assets-v1.php';
if(preg_match('~(?:^|/)admin(?:/|$)~',(string)($_SERVER['SCRIPT_NAME']??'')))return;
if(!$orbUser||!has_permission('chat.access',$orbUser)||!empty($GLOBALS['VP3_AGENT_ORB_RENDERED']))return;
$GLOBALS['VP3_AGENT_ORB_RENDERED']=true;
if(is_readable(__DIR__.'/footer-media-v1.php')){require_once __DIR__.'/footer-media-v1.php';echo vp3_footer_media_assets_v1($orbUser);}
require_once __DIR__.'/phone-workspace-ui-v1.php';
// Also covers admin/public member pages that do not use member-header.php.
echo vp3_phone_workspace_runtime_v1($orbUser);
if(!in_array(basename((string)($_SERVER['SCRIPT_NAME']??'')),['chat.php','chat-legacy-v108.php'],true)){
    require_once __DIR__.'/member-transcriptions-v1.php';echo vp3_member_transcriptions_runtime_v1($orbUser);
}
require_once __DIR__.'/participant-updates-v1.php';
require_once __DIR__.'/agent-catch-up-v1.php';
require_once __DIR__.'/agent-page-specialists-v1.php';
$orbPage=basename((string)($_SERVER['SCRIPT_NAME']??''));
require_once __DIR__.'/chat-settings-v237.php';
$orbAgentId=0;
try{
    if(db()&&function_exists('user_agent_system_schema_ready_v236')&&user_agent_system_schema_ready_v236(db())){
        $orbAgents=user_agents_list_v236(db(),(int)$orbUser['id'],true);
        $orbDefault=null;foreach($orbAgents as $candidate)if(!empty($candidate['is_default'])){$orbDefault=$candidate;break;}
        $orbAgentId=(int)(($orbDefault?:($orbAgents[0]??[]))['id']??0);
        if(basename((string)($_SERVER['SCRIPT_NAME']??''))==='stems.php'&&(int)($_GET['conversation_id']??0)>0){
            $orbConversation=db()->prepare('SELECT user_agent_id FROM chat_conversations WHERE id=? AND user_id=? LIMIT 1');
            $orbConversation->execute([(int)$_GET['conversation_id'],(int)$orbUser['id']]);$orbStoredAgent=$orbConversation->fetchColumn();
            if($orbStoredAgent!==false){
                if((int)$orbStoredAgent===0)$orbAgentId=0;
                else{$orbNamed=user_agent_get_v236(db(),(int)$orbUser['id'],(int)$orbStoredAgent);if($orbNamed&&!empty($orbNamed['is_active']))$orbAgentId=(int)$orbStoredAgent;}
            }
        }
    }
}catch(Throwable $ignored){}
// The Canvas catalog has already resolved this owner-scoped Agent on the server.
$orbCanvasContext=isset($vp3CanvasPageAgentId)&&is_int($vp3CanvasPageAgentId)&&$vp3CanvasPageAgentId>=0;
if($orbCanvasContext)$orbAgentId=$vp3CanvasPageAgentId;
$orbChatUrl=url('/chat.php'.($orbCanvasContext?'?agent='.($orbAgentId?:'system'):''));
try{$participantUpdatesEnabled=db()?vp3_participant_settings_v1(db(),$orbUser)['enabled']:true;}catch(Throwable $e){$participantUpdatesEnabled=true;}
// The optional motion module must never interrupt the member page during a partial upload.
$orbMotionModuleFile=dirname(__DIR__).'/modules/agent-motion-v1.js';
$orbMotionModuleHash=is_readable($orbMotionModuleFile)?hash_file('sha256',$orbMotionModuleFile):false;
$orbMotionModuleVersion=is_string($orbMotionModuleHash)?substr($orbMotionModuleHash,0,12):'unavailable';
$orbTaskControlsTimezone=null;
try{if(function_exists('user_calendar_default_timezone_v1300')&&db() instanceof PDO)$orbTaskControlsTimezone=user_calendar_default_timezone_v1300(db(),$orbUser);}catch(Throwable $ignored){}
$orbCreativePage=in_array($orbPage,['production-desk.php','productions.php','video-editor.php'],true);
$orbVoicePath=dirname(__DIR__).'/premium-voice-v117.js';
$orbVoiceScript=url('/premium-voice-v117.js?v='.($orbCreativePage&&is_file($orbVoicePath)?substr(hash_file('sha256',$orbVoicePath),0,12):'eyes-v1348'));
$orbDrawerScript=url('/chat-notifications-drawer-v240.js?v='.substr(hash_file('sha256',dirname(__DIR__).'/chat-notifications-drawer-v240.js'),0,12));
?>
<?php if($orbCreativePage): ?>
<link rel="preload" as="script" href="<?= e($orbVoiceScript) ?>">
<link rel="preload" as="script" href="<?= e($orbDrawerScript) ?>">
<?php endif ?>
<link rel="stylesheet" href="<?= e(url('/agent-orb.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-orb.css'),0,12))) ?>">
<link rel="stylesheet" href="<?= e(url('/agent-orb-particles.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-orb-particles.css'),0,12))) ?>">
<script src="<?= e(url('/agent-image-concept-controls.js?v='.substr(hash_file('sha256',dirname(__DIR__).'/agent-image-concept-controls.js'),0,12))) ?>"></script>
<script>window.VP3_ORB_CONFIG=<?= json_encode(['ownerKey'=>(string)$orbUser['id'],'agentId'=>$orbAgentId,'shape'=>chat_settings_agent_orb_shape_v237(db(),(int)$orbUser['id']),'orbShapeReady'=>chat_settings_agent_orb_shape_schema_ready_v237(db()),'settingsEndpoint'=>url('/api/chat-settings-v237.php'),'participantUpdatesEnabled'=>$participantUpdatesEnabled,'chatUrl'=>$orbChatUrl,'motionModuleUrl'=>url('/modules/agent-motion-v1.js?v='.$orbMotionModuleVersion),'motionTrainingEndpoint'=>url('/api/agent-motion-training-v1.php'),'eyesEndpoint'=>url('/api/agent-eyes.php'),'participantUpdatesEndpoint'=>url('/api/participant-updates-v1.php'),'tvEndpoint'=>url('/api/tv-watching-v1.php'),'screenEndpoint'=>url('/api/agent-screen-share-v1.php'),'screenInsightsEndpoint'=>url('/api/agent-screen-insights-v1.php'),'screenSessionsEndpoint'=>url('/api/agent-screen-sessions-v1.php'),'screenAudioEndpoint'=>url('/api/agent-screen-audio-v1.php'),'remindersEndpoint'=>url('/api/agent-reminders-v1.php'),'participantsEndpoint'=>url('/api/studio-participants.php'),'csrf'=>csrf_token(),'agentVoiceEnabled'=>member_agent_voice_enabled($orbUser),'chatEndpoint'=>url('/api/chat.php'),'notificationsEndpoint'=>url('/api/chat-notifications-brain-v240.php'),'topOfMindEndpoint'=>url('/api/agent-top-of-mind-v1.php'),'specialistPage'=>vp3_agent_page_specialist_v1($orbPage)?$orbPage:null,'pageEngagementEndpoint'=>url('/api/agent-page-engagement-v1.php'),'presentationEndpoint'=>url('/api/cognitive-presentation-v510.php'),'activityEndpoint'=>url('/api/agent-activity-hub-v1.php'),'taskControlsEndpoint'=>url('/api/agent-task-controls-v1.php'),'taskControlsTimezone'=>$orbTaskControlsTimezone,'emailCallSettingsApi'=>url('/api/agent-email-calls-v1.php'),'imageStudioEndpoint'=>url('/api/chat-image-studio-v1.php'),'opportunityBoardEndpoint'=>url('/api/agent-opportunities.php'),'coordinationRulesEndpoint'=>url('/api/agent-coordination-rules-v1.php'),'specialistSettings'=>['connections'=>url('/connections.php'),'planning'=>url('/scheduling.php'),'imagesAdmin'=>has_permission('ai.manage',$orbUser)?url('/admin/ai.php'):'','developmentAdmin'=>user_has_role('admin',$orbUser)?url('/admin/agent-development.php'):''],'workingAttentionBinding'=>vp3_catch_up_page_binding_v1($orbUser),'trainedVoiceUrl'=>url('/voice-trained-client.js?v=v1346'),'voiceFeatureUrl'=>url('/voice-profile-core.js?v='.substr(hash_file('sha256',dirname(__DIR__).'/voice-profile-core.js'),0,12)),'voiceScript'=>$orbVoiceScript,'drawerScript'=>$orbDrawerScript],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES) ?>;</script>
<script src="<?= e(url('/agent-eyes-core.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-eyes-core.js'),0,12))) ?>" defer></script>
<link rel="stylesheet" href="<?= e(url('/chat-notifications-drawer-v240.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/chat-notifications-drawer-v240.css'),0,12))) ?>">
<link rel="stylesheet" href="<?= e(url('/agent-top-of-mind-v1.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-top-of-mind-v1.css'),0,12))) ?>">
<link rel="stylesheet" href="<?= e(url('/agent-activity-hub-v1.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-activity-hub-v1.css'),0,12))) ?>">
<link rel="stylesheet" href="<?= e(url('/agent-email-call-settings-v1.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-email-call-settings-v1.css'),0,12))) ?>">
<script src="<?= e(url('/agent-email-call-settings-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-email-call-settings-v1.js'),0,12))) ?>" defer></script>
<link rel="stylesheet" href="<?= e(url('/task-workspace-v1.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/task-workspace-v1.css'),0,12))) ?>">
<script src="<?= e(url('/task-controls-voice-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/task-controls-voice-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/task-workspace-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/task-workspace-v1.js'),0,12))) ?>" defer></script>
<?php if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'chat.php'): ?>
<script src="<?= e(url('/phone-stop-voice-review-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/phone-stop-voice-review-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/phone-route-errands-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/phone-route-errands-v1.js'),0,12))) ?>" defer></script>
<?php endif; ?>
<script src="<?= e(url('/task-chat-actions-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/task-chat-actions-v1.js'),0,12))) ?>" defer></script>
<link rel="stylesheet" href="<?= e(url('/video-rough-cut-v1.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/video-rough-cut-v1.css'),0,12))) ?>">
<script data-rough-cut-endpoint="<?= e(url('/api/video-rough-cut-v1.php')) ?>" src="<?= e(url('/video-rough-cut-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/video-rough-cut-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-activity-hub-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-activity-hub-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-top-of-mind-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-top-of-mind-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-orb-adapter.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-orb-adapter.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-live-context-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-live-context-v1.js'),0,12))) ?>" defer></script>
<link rel="stylesheet" href="<?= e(url('/participant-updates-v1.css?v=3')) ?>">
<script src="<?= e(url('/participant-updates-v1.js?v=2')) ?>" defer></script>
<script src="<?= e(url('/participant-recovery-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/participant-recovery-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-participant-continuity.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-participant-continuity.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-orb.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-orb.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/chat-loading-progress-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/chat-loading-progress-v1.js'),0,12))) ?>" defer></script>
<?= vp3_agent_phone_shell_assets_v1($orbUser) ?>
<link rel="stylesheet" href="<?= e(url('/agent-page-engagement-v1.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-page-engagement-v1.css'),0,12))) ?>">
<script src="<?= e(url('/agent-page-engagement-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-page-engagement-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-orb-particles.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-orb-particles.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-eyes-profile-guide.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-eyes-profile-guide.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/agent-eyes-creative-photos.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-eyes-creative-photos.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/agent-eyes-live-participants.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-eyes-live-participants.js'), 0, 12))) ?>" defer></script>
<link rel="stylesheet" href="<?= e(url('/agent-eyes-photoshoot.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-eyes-photoshoot.css'),0,12))) ?>">
<script data-camera-api="<?= e(url('/api/agent-eyes-photoshoot.php')) ?>" src="<?= e(url('/agent-eyes-photoshoot.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-eyes-photoshoot.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-eyes.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-eyes.js'), 0, 12))) ?>" defer></script>
<link rel="stylesheet" href="<?= e(url('/agent-motion-v1.css?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-motion-v1.css'),0,12))) ?>">
<script src="<?= e(url('/agent-motion-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-motion-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-screen-review-v1.js?v=1')) ?>" defer></script>
<script src="<?= e(url('/agent-screen-watch-zone.js?v=2')) ?>" defer></script>
<script src="<?= e(url('/agent-screen-share.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-screen-share.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-trained-voice.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-trained-voice.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-voice-guard.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-voice-guard.js'),0,12))) ?>" defer></script>

<script src="<?= e(url('/agent-tv-watching.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-tv-watching.js'),0,12))) ?>" defer></script>

<script src="<?= e(url('/agent-orb-motion.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-orb-motion.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/agent-welcome.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-welcome.js'),0,12))) ?>" defer></script>

<script src="<?= e(url('/agent-response-window.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/agent-response-window.js'),0,12))) ?>" defer></script>

<script src="<?= e(url('/agent-reminders.js?v=participant-updates-v1')) ?>" defer></script>

<link rel="stylesheet" href="<?= e(url('/chat-voice-enrollment-v1.css?v=voice-learning-v1')) ?>">
<script src="<?= e(url('/chat-voice-enrollment-v1.js?v=' . substr(hash_file('sha256', dirname(__DIR__) . '/chat-voice-enrollment-v1.js'), 0, 12))) ?>" defer></script>

<script src="<?= e(url('/chat-participant-setup-v2.js?v=1')) ?>" defer></script>
