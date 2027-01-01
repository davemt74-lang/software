<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_permission('account.access');
require_once __DIR__.'/includes/fitness-followups-v28.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: SAMEORIGIN');
$db=db();
$user=current_user();
if (!$user || !$db) redirect(url('/login.php'));
if (!vp3_fitness_private_v2($user)) {http_response_code(403); exit;}
$owner=(int)$user['id'];
$isPost=$_SERVER['REQUEST_METHOD']==='POST';
if ($isPost && (!verify_csrf() || ($_POST['fitness_owner']??null)!==(string)$owner)) {
    http_response_code(403);
    exit;
}
vp3_fit_install_v1($db);
vp3_fit_follow_install_v28($db);
if ($isPost) {
    $choice=$_POST['choice']??null;
    $revision=$_POST['fitness_revision']??null;
    if ($choice==='withdraw') {
        $stamp=$_POST['workout_stamp']??null;
        if (is_string($stamp)&&vp3_fit_withdraw_v30($db,$user,$stamp))
            flash('fitness-notice','Workout withdrawn. Your Fitness journal is unchanged.');
        else flash('fitness-error','Your sharing settings or workout changed. Review the latest reports.');
        redirect(url('/fitness-specialist.php'));
    }
    if (is_string($choice) && str_starts_with($choice,'nutrition-')) {
        try {
            $ok=$choice==='nutrition-schedule'?vp3_nutrition_schedule_v29($db,$user,$_POST,time()):
                (is_string($_POST['nutrition_revision']??null) && vp3_nutrition_choice_v29($db,$user,$choice,$_POST['nutrition_revision']));
            if ($ok) flash('fitness-notice',match($choice) {
                'nutrition-allow'=>'Nutrition enabled. Preview each date you want to share in Food & Diet.',
                'nutrition-pause'=>'Nutrition and daily reviews paused. Previously shared totals are hidden.',
                'nutrition-clear'=>'Nutrition sharing stopped and shared nutrition totals deleted.',
                default=>'Nutrition delivery preferences saved.',
            });
            else flash('fitness-error','Review your current nutrition permissions and schedule before saving.');
        } catch(Throwable $e) {
            flash('fitness-error','Check your Fitness connection and try again.');
        }
        redirect(url('/fitness-specialist.php#nutrition'));
    }
    if ($choice==='followups'||$choice==='reminder') {
        try {
            if ($choice==='reminder') {
                flash('fitness-notice',vp3_fit_reminder_v28($db,$user,$_POST));
            } elseif (vp3_fit_follow_save_v28($db,$user,$_POST,time())) {
                flash('fitness-notice','Main Feed preferences saved.');
            } else {
                flash('fitness-error','Check your current permissions, time and time zone before saving.');
            }
        } catch(InvalidArgumentException $e) {
            flash('fitness-error',$e->getMessage());
        } catch(Throwable $e) {
            flash('fitness-error','Access or availability changed. Review your settings and try again.');
        }
        redirect(url('/fitness-specialist.php'));
    }
    if (!is_string($choice) || !is_string($revision) || !vp3_fit_choice_v1($db,$user,$choice,$revision)) {
        flash('fitness-error','Your connection or permissions changed. Review the current settings and try again.');
    } else {
        flash('fitness-notice',match ($choice) {
            'pause'=>'Sharing paused. Your saved VP3 reports are hidden.',
            'clear'=>'Sharing paused and all VP3 workout reports deleted.',
            'allow-detail'=>'Detailed reports are allowed. Choose a workout to share in Fitness.',
            default=>'Only summaries are allowed. Choose a workout to share in Fitness.',
        });
    }
    redirect(url('/fitness-specialist.php'));
}
$access=vp3_fit_access_v1($db,$user);
$grant=vp3_fit_approval_v1($db,$owner);
$active=$access==='available'&&$grant!=='';
$detail=$active&&vp3_fit_detailed23($grant);
$reports=[];$p=[];
if($active){
    $reports=vp3_fit_latest_v30($db,$owner,$grant);
    $p=vp3_fit_progress_v1($db,$user);
}
$clock=static fn(int $s)=>sprintf('%d:%02d',intdiv($s,60),$s%60);
$show=static fn($n,$unit)=>$n===null?'—':$n.$unit;
$memberHeaderUser=$user;
$memberHeaderTitle='Fitness Specialist';
$memberHeaderSubtitle='Review shared workouts, nutrition and permissions.';
$memberHeaderActions='<a class="account-shell-button" href="'.e(url('/connections.php?app=fitness#connections-app-fitness')).'">Connections</a>';
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Fitness Specialist · VP3</title>
<link rel="stylesheet" href="<?=e(url('/chat.css?v=82'))?>">
<link rel="stylesheet" href="<?=e(url('/account.css?v=account-light-20260904'))?>">
<style>
.fit-page{font:15px/1.5 system-ui;font-variant-numeric:tabular-nums;max-width:960px;color:#182230;overflow-wrap:anywhere}
.fit-page .account-panel,.fit-page .session{border:1px solid #d7dee5;background:#fff;border-radius:16px;padding:20px;margin:14px 0}
.fit-page :is(h1,h2,h3,p){margin:0}
.fit-page h1{font-size:clamp(26px,4vw,36px);line-height:1.18;letter-spacing:-.045em}
.fit-page h2{letter-spacing:-.03em;font-size:22px}
.fit-page h3{font-size:16px;margin-top:18px}
.fit-page p{margin:10px 0;color:#465467}
.fit-page small{font-weight:650;font-size:12px;letter-spacing:.04em;color:#12684d;text-transform:uppercase}
.fit-page :is(form,.split){display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.fit-page a{color:#135a83;text-underline-offset:4px}
.fit-page a:hover{color:#123f59}
.fit-page summary{cursor:pointer;font-weight:650;padding:5px 0}
.fit-page summary::marker{color:#187157}
.fit-page button{cursor:pointer;border:1px solid #c8d0da;background:#fff;color:#233246;font:inherit;font-weight:600;border-radius:10px;padding:11px 15px}
.fit-page button.main{background:#183e35;color:#fff}
.fit-page button[value=clear]{color:#a3222c}
.fit-page button:hover{border-color:#167259;box-shadow:0 1px 3px #103c2e2b}
.fit-page form{margin-top:14px;justify-content:flex-start}
.fit-page details+details{border-top:1px solid #e5e9ef}
.fit-page details{padding:8px 0}
.fit-page .session{padding:14px 20px}
.fit-page .session[open] summary{margin-bottom:10px}
.fit-page .muted{color:#566577;font-size:14px}
.fit-page .stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(145px,100%),1fr));gap:10px;margin:14px 0}
.fit-page .stat{padding:12px 14px;background:#eff5f3;border-radius:10px;color:#3a5c54;font-size:13px}
.fit-page .stat b{display:block;font-size:23px;color:#173a32;letter-spacing:-.02em}
.fit-page table{width:100%;text-align:right;border-collapse:collapse;margin:12px 0;table-layout:fixed;font-size:14px}
.fit-page :is(th,td){padding:9px 0;border-bottom:1px solid #e5e9ef;overflow-wrap:anywhere}
.fit-page th{color:#45576a;font-weight:600}
.fit-page :is(th,td):first-child{width:45%;text-align:left;padding-right:6px}
.fit-page td[data-gauge]{background:linear-gradient(90deg,transparent 0 calc(100% - var(--pct)),#249472 calc(100% - var(--pct))) no-repeat right bottom/100% 3px}
.fit-page ul{list-style:none;margin:6px 0;padding:0}
.fit-page li{border-bottom:1px solid #e5e9ef;padding:12px 0}
.fit-page li p{font-size:14px;margin:4px 0}
.fit-page label{display:block;font-size:14px;font-weight:600}
.fit-page :is(select,input[type=time],input[type=datetime-local]){display:block;max-width:100%;border:1px solid #c8d0da;border-radius:9px;background:white;color:inherit;font:inherit;padding:9px;margin-top:4px}
.fit-page fieldset{min-width:0;display:flex;flex-wrap:wrap;gap:12px;align-items:center;border:0;width:100%;padding:0;margin:0}
.fit-page .actions{margin-top:14px}
.fit-page .review{border-left:3px solid #16805e;margin-top:14px;padding-left:14px}
@media(max-width:520px){
    .fit-page .account-panel,.fit-page .session{padding:14px}
    .fit-page .stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:6px}
    .fit-page .stat{padding:10px 7px}
    .fit-page .stat b{font-size:19px}
    .fit-page button{width:100%}
    .fit-page :is(td,th){font-size:13px}
}
</style></head><body>
<div class="chat-app">
<?php $workspaceSidebarUser=$user; $workspaceSidebarActive='account'; require __DIR__.'/includes/workspace-sidebar-v82.php'; ?>
<div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
<main class="chat-main account-chat-main">
<?php require __DIR__.'/includes/member-header.php'; ?>
<section class="account-canvas">
<div class="account-canvas-inner fit-page">
<div class="split"><h1>Fitness Specialist</h1><a href="https://fitness.vp3.me/#account">Open VP3 Fitness ↗</a></div>
<small>Workouts &nbsp; / &nbsp; <?=$active?($detail?'Detailed reports allowed':'Summaries only'):'Sharing off'?></small>
<?php if ($notice=flash('fitness-notice')): ?><div class="account-alert success" role="status"><?=e($notice)?></div><?php endif ?>
<?php if ($error=flash('fitness-error')): ?><div class="account-alert error" role="alert"><?=e($error)?></div><?php endif ?>
<section class="account-panel">
<details <?=!$active?'open':''?>><summary>Workout sharing</summary>
<?php if($access==='locked'):?><p>Activate Fitness Specialist in <a href="<?=e(url('/connections.php?app=fitness#connections-app-fitness'))?>">Connections</a> with an eligible plan and an available specialist slot.</p>
<?php elseif($access==='disconnected'):?><p>To receive workout reports, <a href="https://fitness.vp3.me/#connect-vp3">link your VP3 account in Fitness</a>.</p>
<?php else:?><p>Summaries include workout times, activities and estimated calories. Detailed reports add sets, reps, assigned weights, movement range, effort and estimated muscle timing. Both exclude body weight, recordings and raw camera data. Partner workouts require a separate preview in Fitness and share only your personal summary.</p>
<p>Choose what to send in <a href="https://fitness.vp3.me/#account">Fitness → My account</a>. Changing permissions resets automatic sharing. Allowing details also makes past detailed reports available again.</p><?php endif?>
<p class="muted">Pausing hides saved reports. Clearing removes them from VP3 and stops sharing. Your Fitness history and existing chat replies stay in place.</p>
<form method="post"><?=csrf_field()?>
<input type="hidden" name="fitness_owner" value="<?=$owner?>">
<input type="hidden" name="fitness_revision" value="<?=e(vp3_fit_revision_v1($owner,$grant))?>">
<?php if($access==='available'&&(!$active||$detail)):?><button class="<?=!$active?'main':''?>" name="choice" value="allow"><?=$detail?'Switch to summaries':'Allow summaries'?></button><?php endif?>
<?php if($access==='available'&&!$detail):?><button class="<?=$active?'main':''?>" name="choice" value="allow-detail">Allow detailed reports</button><?php endif?>
<?php if($grant!==''):?><button name="choice" value="pause">Pause sharing</button><?php endif?>
<button name="choice" value="clear" onclick="return confirm('Delete all workout reports here and pause sharing?')">Clear reports</button>
</form></details></section>
<?php require __DIR__.'/includes/fitness-nutrition-panel-v29.php'; ?>
<?php if ($active) require __DIR__.'/includes/fitness-follow-panel-v28.php'; ?>
<?php if($active&&$p):
 $answers=vp3_fit_answers_v1($p);$stat=$p['detailed_weeks'][0]??null;$previous=$p['detailed_weeks'][1]??null;?>
<section class="account-panel"><small>7 days ending <?=e($p['ending_utc'])?> UTC</small>
<div class="stats">
<div class="stat">Tracked · min/sec<b><?=$clock($p['last_7_days_seconds'])?></b></div>
<div class="stat">Workouts shared<b><?=$p['last_7_days_reports']?></b></div>
<?php if(!empty($stat['reports'])):?><div class="stat">Sets detected<b><?=$stat['sets']?></b></div><div class="stat">Reps detected<b><?=$stat['reps']?></b></div>
<div class="stat">Effort points<b><?=number_format($stat['effort'],1)?></b></div><?php endif?></div>
<?php if(!empty($stat['reports'])):?><p class="muted">Set totals cover <?=$stat['reports']?> detailed <?= $stat['reports']===1?'workout':'workouts'?> · <?=number_format($stat['volume_lb'],1)?> lb of assigned volume.<?php if(!empty($previous['reports'])):?> Previous 7 days · <?=$previous['reps']?> reps in <?=$previous['reports']?> detailed <?= $previous['reports']===1?'workout':'workouts'?>.<?php endif?></p><?php endif?>
<h2>Workout review</h2>
<?php if(($_GET['review']??'')==='latest'):?><div class="review">
<?php foreach(vp3_fit_brief_v1($db,$user) as $line):?><p><?=e($line)?></p><?php endforeach?></div>
<?php else:?><p><a href="?review=latest">Review latest workout →</a></p><?php endif?>
<?php foreach(['How has my tracked time changed?','Which move did I practice most?','What should I review next?'] as $i=>$question):?>
<details><summary><?=e($question)?></summary><p><?=e($answers[$i])?></p></details>
<?php endforeach?>
<p class="muted">Comparisons use shared reports only. For background reviews, select Proactive in your VP3 specialist settings.</p>
<div class="actions"><a href="https://fitness.vp3.me/#plan-review">Preview an editable routine →</a></div></section>
<?php endif?>
<?php if($active):?><h2>Latest workouts</h2><?php if(!$reports):?><p>No reports yet. <a href="https://fitness.vp3.me/#account">Choose a workout to share →</a></p><?php endif?>
<?php foreach($reports as [$s,$rev,$stamp]):
 $values=array_filter(array_column($s['moves'],2),'is_int');$d=$s['details']??null;?>
<details class="session"><summary><?=e(gmdate('M j, Y · H:i',$s['started']))?> UTC &nbsp; · &nbsp; <?=$clock($s['seconds'])?><?= $values?' · ≈ '.array_sum($values).' kcal':''?><?=$d?' · Detailed':''?></summary>
<table aria-label="Activities"><tr><th>Activity</th><th>Seconds</th><th>Est. kcal</th></tr>
<?php foreach($s['moves'] as [$name,$sec,$k]):?><tr><td><?=e($name)?></td><td><?=$sec?></td><td><?=$k??'—'?></td></tr><?php endforeach?></table>
<?php if($d):?>
<div class="stats"><div class="stat">Sets<b><?=$d['totalSets']?></b></div><div class="stat">Reps<b><?=$d['totalReps']?></b></div><div class="stat">Volume · lb<b><?=number_format($d['totalVolume'],1)?></b></div><div class="stat">Effort points<b><?=number_format($d['effort'],1)?></b></div></div>
<?php if($d['sets']):?><h3><?=$d['totalSets']>48?'Latest 48 sets':'Set details'?></h3>
<ul><?php foreach($d['sets'] as $set):?>
<li><div class="split"><b><?=e($set[0])?> · <?=e(vp3_fit_pattern23($set[1]))?></b><small><?=$set[4]?> <?=$set[4]===1?'rep':'reps'?> · <?=$set[7]?> pts</small></div>
<p><?=$set[5]?> s moving · <?=$set[6]?>° mean range</p>
<p>Left <?=$show($set[2],' lb')?> / <?=$show($set[8],'°')?> &nbsp; · &nbsp; Right <?=$show($set[3],' lb')?> / <?=$show($set[9],'°')?></p></li>
<?php endforeach?></ul><?php endif?>
<h3>Estimated muscle engagement</h3>
<table aria-label="Estimated muscle engagement"><tr><th>Muscle</th><th>Left</th><th>Right</th></tr>
<?php foreach(vp3_fit_muscles23() as $i=>$name):?><tr><td><?=e($name)?></td>
<?php foreach([0,1] as $j):$v=$d['muscles'][2*$i+$j];?><td data-gauge style="--pct:<?=min(100,round(100*$v/$s['seconds']))?>%"><?=$v?> s</td><?php endforeach?></tr><?php endforeach?></table>
<p class="muted">Effort and engagement are estimates from tracked movement. Volume uses assigned weights. A dash indicates unavailable data.</p>
<?php endif?>
<p class="muted">Calorie totals cover activities with estimates only.</p>
<?php if($stamp!==''):?>
<form method="post"><?=csrf_field()?>
<input type="hidden" name="fitness_owner" value="<?=$owner?>">
<input type="hidden" name="workout_stamp" value="<?=e($stamp)?>">
<button name="choice" value="withdraw" onclick="return confirm('Withdraw this report from VP3 and keep your Fitness journal?')">Withdraw this report</button>
</form>
<?php else:?><p class="muted">Manage this earlier report in <a href="https://fitness.vp3.me/#account">Fitness → My account</a>.</p><?php endif?>
</details>
<?php endforeach;endif?>
</div></section></main></div></body></html>
