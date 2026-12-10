<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/specialist-training-dashboard-v1.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
$sessions=[]; $reminders=[]; $remindersReady=false;
$cards = []; $error = '';
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new RuntimeException('Use GET to open the dashboard.',405);
    if (!current_user()) throw new RuntimeException('Sign in to see your training.',403);
    $cards = vp3_training_dashboard_v1(db(),current_user(),$sessions);
    $remindersReady=table_exists('specialist_training_reminders_v1') && user_calendar_schema_ready_v1300(db());
    if ($remindersReady) foreach (vp3_training_rows_v1(db(),'SELECT lesson,attempt FROM specialist_training_reminders_v1 WHERE owner_user_id=?',[current_user()['id']]) as $row) {
        $reminders[$row['lesson']][$row['attempt']]=true;
    }
} catch (Throwable $ex) {
    $denied = in_array((int)$ex->getCode(),[403,405],true);
    http_response_code($denied ? (int)$ex->getCode() : 503);
    $error = $denied ? $ex->getMessage() : 'Specialist Training could not load. Refresh to try again.';
}
$published=array_filter($cards,static fn(array $card)=>!empty($card['courses']));
$lessons=[];
foreach ($published as $card) {
    foreach ($card['courses'] as $course) $lessons[]=$course+['specialist'=>$card['name']];
}
$completed=array_filter($lessons,static fn(array $course)=>$course['best']===$course['total']);
$suggestion=vp3_training_suggestion_v1($cards,$sessions);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Specialist Training</title>
<link rel="stylesheet" href="<?=e(url('/chat.css?v=82'))?>">
<link rel="stylesheet" href="<?=e(url('/specialist-training-dashboard.css?v=1'))?>">
</head>
<body>
<?php if ($error): ?>
<main class="training-dashboard"><h1>Specialist Training</h1><p role="alert"><?=e($error)?></p></main>
<?php else: ?>
<div class="chat-app">
<?php require __DIR__.'/includes/main-sidebar.php'; ?>
<div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
<main class="chat-main training-main" aria-labelledby="training-title">
<?php
$memberHeaderTitle = 'Specialist Training';
require __DIR__.'/includes/member-header.php';
?>
<div class="training-scroll"><div class="training-dashboard">
<h1 id="training-title" class="training-page-heading">Specialist Training</h1>
<?php if ($cards): ?><p><?=count($cards)?> specialists · <?=count($completed)?> of <?=count($lessons)?> published lessons completed</p><?php endif; ?>
<?php if ($suggestion): ?><section aria-label="Suggested training"><h2>Suggested training</h2>
<a href="<?=e($suggestion['url'])?>"><?=e($suggestion['action'].' · '.$suggestion['lesson'])?></a>
<p><?=e($suggestion['next'])?> · <?=(int)$suggestion['stage']?> of <?=(int)$suggestion['total']?> checkpoints completed</p></section><?php endif; ?>
<?php if ($completed): ?><section aria-label="Completed training"><h2>Completed training</h2>
<ul><?php foreach ($completed as $course): ?><li><?=e($course['specialist'])?> · <strong><?=e($course['lesson'])?></strong></li><?php endforeach; ?></ul></section><?php endif; ?>
<?php if ($sessions): ?><section id="continue-training"><h2>Continue training</h2><div class="training-grid">
<?php foreach ($sessions as $lesson=>$attempts): foreach ($attempts as $attempt=>$session): ?>
<article class="training-resume-card"><h3><?=e($session['name'])?></h3><p><?=e($session['specialist'])?> · <?=(int)$session['stage']?> of <?=$session['total']?> checkpoints<?=e($session['detail']?' · '.$session['detail']:'')?></p>
<p>Next step · <?=e(vp3_training_steps_v1($lesson)[(int)$session['stage']])?></p>
<a href="<?=e($session['url'])?>">Resume lesson</a>
<?php if ($remindersReady): ?> · <a href="<?=e(vp3_training_reminder_link_v1($lesson,(string)$attempt))?>"><?=isset($reminders[$lesson][$attempt])?'Manage reminder':'Remind me'?></a><?php endif; ?></article>
<?php endforeach; endforeach; ?></div></section><?php endif; ?>
<?php foreach (['Your lessons'=>$published,'Upcoming lessons'=>array_diff_key($cards,$published)] as $group=>$rows): if (!$rows) continue; ?>
<section><h2><?=e($group)?></h2><div class="training-grid">
<?php foreach ($rows as $card): ?>
<article class="training-card" id="specialist-<?=e($card['id'])?>">
<div class="training-heading"><?php if ($card['photo']): ?><img loading="lazy" width="48" height="48" alt="" src="<?=e(url('/media-library-file-v86.php').'?id='.$card['photo'])?>"><?php endif; ?>
<div><?php if ($card['name']!==$card['label']): ?><small><?=e($card['label'])?></small><?php endif; ?>
<h3><?=e($card['name'])?></h3><small><?=e($card['admin_only']?'Administrator specialist':($card['active']?'Enabled':($card['available']?'Turned off':'Unavailable for this account')))?></small></div></div>
<?php foreach ($card['courses'] as $course): ?><h4><?=e($course['lesson'])?></h4><p><?=$course['best']?> of <?=$course['total']?> checkpoints earned</p><progress aria-label="<?=e($course['lesson'].' progress')?>" value="<?=$course['best']?>" max="<?=$course['total']?>"></progress>
<?php if ($course['note']): ?><p><?=e($course['note'])?></p><?php endif; ?>
<?php if ($course['url']): ?><p><a class="training-start" aria-label="<?=e($course['action'].' · '.$course['lesson'])?>" href="<?=e($course['url'])?>"><?=e($course['action'])?></a></p><?php endif; ?>
<?php endforeach; ?>
<?php if (!$card['courses']): ?><p><?=e($card['description'])?></p><?php endif; ?>
<?php if ($card['planned']): ?><details class="training-planned"><summary>Upcoming lessons (<?=count($card['planned'])?>)</summary>
<ul><?php foreach ($card['planned'] as $title): ?><li><?=e($title)?></li><?php endforeach; ?></ul></details><?php endif; ?>
<div class="training-links">
<a aria-label="<?=e('Edit specialist · '.$card['name'])?>" href="<?=e($card['edit'])?>">Edit specialist</a></div></article>
<?php endforeach; ?></div></section><?php endforeach; ?>
</div></div>
</main>
</div>
<?php endif; ?>
</body>
</html>
