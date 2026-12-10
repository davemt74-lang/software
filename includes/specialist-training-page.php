<?php
declare(strict_types=1);

/** Render the member shell in its own scope, away from the lesson's form state. */
function vp3_training_page_open(string $title, bool $shopping=false): void
{
    $user=current_user();
    $member=$user && !empty($user['is_active']) && has_permission('account.access',$user)
        && has_permission('chat.access',$user) && vp3_participant_scope_v1()===null;
    ?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=e($title)?> · Specialist Training</title>
<link rel="stylesheet" href="<?=e(url('/chat.css?v=82'))?>">
<link rel="stylesheet" href="<?=e(url('/specialist-training-dashboard.css?v=1'))?>">
<link rel="stylesheet" href="<?=e(url('/specialist-training-lesson.css?v=1'))?>">
<?php if ($shopping): ?><link rel="stylesheet" href="<?=e(url('/task-workspace-v1.css'))?>"><?php endif; ?>
</head><body>
<?php if ($member): ?>
<div class="chat-app">
<?php $mainSidebarActive='specialist_training'; require __DIR__.'/main-sidebar.php'; ?>
<div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
<main class="chat-main training-main">
<?php $memberHeaderTitle='Specialist Training'; require __DIR__.'/member-header.php'; ?>
<div class="training-scroll">
<?php else: ?>
<div><main><div>
<?php endif; ?>
<div class="training-lesson">
<nav aria-label="Training"><a href="<?=e(url('/specialist-training-dashboard.php'))?>">All Specialist Training</a></nav>
<h1><?=e($title)?></h1>
<?php
}

function vp3_training_page_close(): void
{
    echo '</div></div></main></div></body></html>';
}
