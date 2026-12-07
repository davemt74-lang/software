<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/specialist-training-dashboard-v1.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
$cards = []; $error = '';
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new RuntimeException('Use GET to open the dashboard.',405);
    if (!current_user()) throw new RuntimeException('Sign in to see your training.',403);
    $cards = vp3_training_dashboard_v1(db(),current_user());
} catch (Throwable $ex) {
    $denied = in_array((int)$ex->getCode(),[403,405],true);
    http_response_code($denied ? (int)$ex->getCode() : 503);
    $error = $denied ? $ex->getMessage() : 'Specialist Training could not load. Refresh to try again.';
}
$published=array_filter($cards,static fn(array $card)=>$card['course']!==null);
$complete=count(array_filter($published,static fn(array $card)=>$card['course']['best']===4));
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Specialist Training</title><link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>"></head>
<body><main class="training-dashboard"><nav><a href="<?=e(url('/home.php'))?>">Home</a> · <a href="<?=e(url('/chat.php'))?>">Agent Chat</a></nav>
<header><h1>Specialist Training</h1><?php if ($cards): ?><p><?=count($cards)?> specialists · <?=$complete?> of <?=count($published)?> published lessons completed</p><?php endif; ?></header>
<?php if ($error): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php foreach (['Your lessons'=>$published,'Upcoming lessons'=>array_diff_key($cards,$published)] as $group=>$rows): if (!$rows) continue; ?>
<section><h2><?=e($group)?></h2><div class="training-grid">
<?php foreach ($rows as $card): $course=$card['course']; ?>
<article class="training-card" id="specialist-<?=e($card['id'])?>">
<div class="training-heading"><?php if ($card['photo']): ?><img loading="lazy" width="48" height="48" alt="" src="<?=e(url('/media-library-file-v86.php').'?id='.$card['photo'])?>"><?php endif; ?>
<div><?php if ($card['name']!==$card['label']): ?><small><?=e($card['label'])?></small><?php endif; ?>
<h3><?=e($card['name'])?></h3><small><?=e($card['admin_only']?'Administrator specialist':($card['active']?'Enabled':($card['available']?'Turned off':'Unavailable for this account')))?></small></div></div>
<?php if ($course): ?><h4><?=e($course['lesson'])?></h4><p><?=$course['best']?> of 4 checkpoints earned</p><progress aria-label="<?=e($course['lesson'].' progress')?>" value="<?=$course['best']?>" max="4"></progress>
<?php if ($course['note']): ?><p><?=e($course['note'])?></p><?php endif; ?>
<?php else: ?><?php if ($card['planned']): ?><h4><?=e($card['planned'])?></h4><?php endif; ?><p><?=e($card['description'])?></p><?php endif; ?>
<div class="training-links"><?php if (!empty($course['url'])): ?><a class="training-start" href="<?=e($course['url'])?>"><?=e($course['action'])?></a><?php endif; ?>
<a aria-label="<?=e('Edit specialist · '.$card['name'])?>" href="<?=e($card['edit'])?>">Edit specialist</a></div></article>
<?php endforeach; ?></div></section><?php endforeach; ?></main></body></html>
