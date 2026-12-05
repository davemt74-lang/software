<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-catch-up-v1.php';
require_once __DIR__.'/includes/production-email-view-v1.php';
require_login();
$user=current_user();
$binding=vp3_catch_up_page_binding_v1($user);
$owner=(int)$user['id'];
$config=[
    'ownerKey'=>(string)$owner,'agentId'=>7,'csrf'=>csrf_token(),'workingAttentionBinding'=>$binding,
    'activityEndpoint'=>'/production-task-activity-fixture','taskControlsEndpoint'=>'/production-task-controls-fixture',
];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/agent-activity-hub-v1.css"><link rel="stylesheet" href="/task-workspace-v1.css">
<?=vp3_production_email_runtime_v1($user,$binding)?>
</head><body>
<div id="sfOnlineRailV109"></div><button id="launchTasks">Tasks and Lists</button><button id="launchVideo">Video Specialist</button><div id="chatThread" data-view="chat"></div>
<form id="chatForm"><textarea id="chatInput">Unsaved Chat draft</textarea></form>
<script>
window.VP3_ORB_CONFIG=<?=json_encode($config,JSON_THROW_ON_ERROR|JSON_HEX_TAG)?>;
window.STONEFELLOW_CHAT={userId:<?= $owner ?>,agentId:7,workingAttentionBinding:window.VP3_ORB_CONFIG.workingAttentionBinding};
window.STONEFELLOW_CHAT_CONTINUITY={conversationId:()=>10,agentId:()=>7,isReady:()=>true,isRestoring:()=>false};
window.VP3TopOfMindFeedV1={specialistNames:{tasks:'Tasks & Lists'}};
</script>
<script src="/chat-specialist-rail-v1.js"></script><script src="/task-controls-voice-v1.js"></script><script src="/video-rough-cut-v1.js" data-rough-cut-endpoint="/api/video-rough-cut-v1.php"></script><script src="/task-workspace-v1.js"></script><script src="/agent-activity-hub-v1.js"></script>
<script>window.VP3ChatSpecialists.update('production:managed',{type:'production',label:'Production Specialist',presence:true,keepLauncher:true,desktop:true,status:'On request'});document.getElementById('launchTasks').onclick=e=>VP3AgentActivityHub.openSpecialist('tasks',e.currentTarget,{label:'Tasks & Lists'});document.getElementById('launchVideo').onclick=e=>VP3AgentActivityHub.openSpecialist('video',e.currentTarget,{label:'Video Specialist'});</script>
</body></html>
