<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-catch-up-v1.php';
require_once __DIR__.'/includes/phone-agent-workspace-v1.php';
require_once __DIR__.'/includes/production-desk-v1.php';
require_once __DIR__.'/includes/production-email-view-v1.php';
require_permission('account.access');require_permission('chat.access');
$user=current_user();$pdo=db();vp3_phone_agent_workspace_owner_v1($pdo,$user);
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
$pid=is_string($_GET['production']??null)&&preg_match('/\A[a-f0-9]{32}\z/D',$_GET['production'])?$_GET['production']:'';
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 · Production Home</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>"><link rel="stylesheet" href="<?= e(url('/production-desk-v1.css?v='.substr(hash_file('sha256',__DIR__.'/production-desk-v1.css'),0,12))) ?>">
<?= vp3_production_email_runtime_v1($user,vp3_catch_up_page_binding_v1($user)) ?>
<link rel="stylesheet" href="<?= e(url('/video-rough-cut-v1.css?v='.substr(hash_file('sha256',__DIR__.'/video-rough-cut-v1.css'),0,12))) ?>">
<script data-rough-cut-endpoint="<?= e(url('/api/video-rough-cut-v1.php')) ?>" src="<?= e(url('/video-rough-cut-v1.js?v='.substr(hash_file('sha256',__DIR__.'/video-rough-cut-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/task-controls-voice-v1.js?v='.substr(hash_file('sha256',__DIR__.'/task-controls-voice-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/production-desk-v1.js?v='.substr(hash_file('sha256',__DIR__.'/production-desk-v1.js'),0,12))) ?>" defer></script></head>
<body class="production-desk-page"><div class="chat-app">
<?php $workspaceSidebarUser=$user;$workspaceSidebarActive='productions';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?><div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
<main class="chat-main"><?php $memberHeaderUser=$user;$memberHeaderTitle='Productions';$memberHeaderSubtitle='Stories, people and production resources';$memberHeaderActions='';require __DIR__.'/includes/member-header.php'; ?>
<section id="production-desk" class="desk-workspace" data-endpoint="<?= e(url('/api/production-desk-v1.php')) ?>" data-production-endpoint="<?= e(url('/api/productions-v1.php')) ?>" data-binding="<?= e(vp3_catch_up_page_binding_v1($user)) ?>" data-csrf="<?= e(csrf_token()) ?>" data-production="<?= e($pid) ?>" data-user="<?= (int)$user['id'] ?>" data-base="<?= e(url('/')) ?>">
<div class="desk-heading"><div><p class="desk-eyebrow">PRODUCTION WORKSPACE</p><h1 id="desk-title">Production Home</h1></div><div id="desk-toolbar" class="desk-actions"></div></div>
<p id="desk-status" role="status" aria-live="polite"><?= vp3_desk_ready_v1($pdo)?'Loading productions…':'Run Database Upgrade for Production Desk.' ?></p>
<div id="desk-home"></div><div id="desk-tools"></div>
<p id="desk-layout-help" hidden>Shared content · Your arrangement. Drag a card handle or focus it and use the arrow keys. Use “Add to folder” to change shared organization.</p>
<div id="desk-stage" class="desk-stage" hidden><svg id="desk-lines" aria-hidden="true"></svg><div id="desk-cards"></div></div>
<div id="desk-bottom"></div><noscript>Enable JavaScript to use Production Desk.</noscript>
</section></main></div><dialog id="desk-dialog" aria-labelledby="desk-dialog-title"><form method="dialog" class="desk-dialog-heading"><h2 id="desk-dialog-title"></h2><button aria-label="Close dialog" value="close">×</button></form><div id="desk-dialog-body"></div></dialog>
<script src="<?= e(url('/member-shell-v77.js?v=20260911')) ?>"></script></body></html>
