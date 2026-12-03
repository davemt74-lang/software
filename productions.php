<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-catch-up-v1.php';
require_once __DIR__.'/includes/phone-agent-workspace-v1.php';
require_once __DIR__.'/includes/production-workspace-v1.php';
require_permission('account.access');require_permission('chat.access');
$user=current_user();$pdo=db();vp3_phone_agent_workspace_owner_v1($pdo,$user);
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
$productionId='';$requested=$_GET['production']??'';$task=$_GET['task']??'';
if(is_string($requested)&&preg_match('/^[a-f0-9]{32}$/D',$requested))$productionId=$requested;
if(vp3_production_ready_v1($pdo)&&is_string($task)&&preg_match('/^[a-f0-9]{32}$/D',$task)){
    try{$productionId=vp3_production_row_v1($pdo,(int)$user['id'],'task',$task)['production_id'];}catch(RuntimeException){}
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 · Productions</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>"><link rel="stylesheet" href="<?= e(url('/productions-v1.css?v='.substr(hash_file('sha256',__DIR__.'/productions-v1.css'),0,12))) ?>">
<script src="<?= e(url('/productions-v1.js?v='.substr(hash_file('sha256',__DIR__.'/productions-v1.js'),0,12))) ?>" defer></script></head>
<body class="production-page"><div class="chat-app">
<?php $workspaceSidebarUser=$user;$workspaceSidebarActive='productions';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?><div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
<main class="chat-main">
<?php $memberHeaderUser=$user;$memberHeaderTitle='Productions';$memberHeaderSubtitle='Stories, capture assignments and progress';$memberHeaderActions='';require __DIR__.'/includes/member-header.php'; ?>
<section id="productions" class="production-workspace" data-endpoint="<?= e(url('/api/productions-v1.php')) ?>" data-binding="<?= e(vp3_catch_up_page_binding_v1($user)) ?>" data-csrf="<?= e(csrf_token()) ?>" data-production="<?= e($productionId) ?>" data-base="<?= e(url('/')) ?>">
<div class="production-toolbar"><h1>Productions</h1><button type="button" id="production-new">+ Production</button><button type="button" id="production-refresh">Refresh progress</button><a href="<?= e(url('/production-desk.php').($productionId!==''?'?production='.$productionId:'')) ?>">Production desk</a><a href="<?= e(url('/video-editor.php')) ?>">Video editor</a><a href="<?= e(url('/phone-tracking.php')) ?>">Connected phones</a></div>
<p id="production-status" role="status" aria-live="polite"><?= vp3_production_ready_v1($pdo)?'Loading productions…':'Run Database Upgrade to create productions and capture assignments.' ?></p>
<div id="production-list" class="production-list"></div><button type="button" id="production-more" hidden>Load more productions</button>
<section id="production-detail" aria-label="Selected production"></section>
<noscript>Enable JavaScript to manage productions.</noscript>
</section></main></div><script src="<?= e(url('/member-shell-v77.js?v=20260911')) ?>"></script></body></html>
