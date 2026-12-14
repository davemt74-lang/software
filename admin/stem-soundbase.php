<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/stem-soundbase-schema.php';
require_once dirname(__DIR__).'/includes/stem-soundbase-report.php';
require_login();
$user=current_user();
if(!user_has_role('admin',$user)){http_response_code(403);exit('Administrator access required.');}
header('Cache-Control: private, no-store');
$adminTitle='VP3 Soundbase';$adminActive='soundbase';
$pdo=db();$owner=max(0,(int)($_GET['artist']??0));$before=max(0,(int)($_GET['before']??0));
$report=$pdo&&stem_listening_ready($pdo)?stem_soundbase_report($pdo,$user,$owner,$before):null;
require __DIR__.'/_header.php';
?>
<section class="admin-section soundbase">
<style>
.soundbase .totals{display:grid;grid-template-columns:repeat(auto-fit,minmax(112px,1fr));gap:8px;margin:18px 0}
.soundbase .totals>div{border:1px solid #8093a855;border-radius:10px;padding:12px}
.soundbase b{display:block;font-size:1.55rem;font-variant-numeric:tabular-nums}
.soundbase h3{margin:24px 0 8px}.soundbase td{overflow-wrap:anywhere}.soundbase form{display:flex;align-items:end;flex-wrap:wrap;gap:8px}
.soundbase .table-wrap{margin:8px 0}.soundbase time{white-space:nowrap}
</style>
<h2>VP3 Soundbase</h2>
<?php if(!$report): ?>
<p>Run Database Upgrade to install Soundbase.</p>
<?php else: ?>
<p>Music brain · Artist submissions, listening results and generated references. A dispatch records a send attempt. Only completed reviews contribute sound traits.</p>
<form method="get"><label>Artist account ID <input type="number" name="artist" min="1" value="<?= $owner?:'' ?>"></label><button type="submit">Filter</button><a href="?">All artists</a></form>
<div class="totals"><?php foreach(['artists'=>'Artists','dispatched'=>'Dispatched','reviewed'=>'Analyzed','generated'=>'WAVs created','adapted'=>'Used feedback','preferred'=>'Preferred','avoided'=>'Avoided'] as $key=>$label): ?>
<div><?= $label ?><b><?= number_format((int)$report['summary'][$key]) ?></b></div>
<?php endforeach; ?></div>
<h3>Studio correction choices</h3>
<p>Counts include active choices shared across the artist’s similar sources, drawn from the latest 1,000 decisions. Song-only and history-only choices stay private.</p>
<div class="totals"><?php foreach(['accept'=>'Accepted','adjust'=>'Adjusted','reject'=>'Rejected','adapted'=>'Used prior choices','copies'=>'WAV copies'] as $key=>$label): ?>
<div><?= $label ?><b><?= number_format((int)$report['corrections'][$key]) ?></b></div>
<?php endforeach; ?></div>
<h3>Music Brain · Learning outcomes</h3>
<p>Compare choices made with and without earlier feedback. Rates describe artist decisions. Different material and small samples can change the results.</p>
<?php
$rate=static fn(int $n,int $total):string=>$total?number_format(100*$n/$total,1).'%':'—';
$labels=['initial'=>'Marker only','learned'=>'Used earlier choices','peak'=>'High peaks','clip'=>'Clipping','balance'=>'Stereo balance']+STEM_STRATEGIES;
$counts=$report['corrections'];
?>
<div class="totals"><?php foreach(['initial'=>$counts['initial'],'learned'=>$counts['learned']]+$counts['issues'] as $group=>$c):
    $n=array_sum($c); ?>
<div><strong><?= e($labels[$group]) ?></strong><b><?= $rate($c['accept'],$n) ?></b>
Accepted as suggested · <?= $c['accept'] ?> of <?= $n ?><br>Adjusted <?= $c['adjust'] ?> · Rejected <?= $c['reject'] ?> (<?= $rate($c['reject'],$n) ?>)</div>
<?php endforeach; ?></div>
<?php if(isset($counts['trials'])): ?>
<h3>Adaptive Production · Same-passage comparisons</h3>
<p>Across artists, how often did they choose the personalized version over the standard one?
Only active choices for similar sources count. Keeping the original is shown separately.</p>
<div class="totals"><?php foreach(['blind'=>'Blind listening','labeled'=>'Labeled listening'] as $mode=>$title):
    $t=$counts['trials'][$mode]; ?>
<div><strong><?= $title ?></strong><b><?= $t['rate']===null?'—':number_format($t['rate'],1).'%' ?></b>
<?= e($t['signal']) ?><br>Personalized <?= $t['personal'] ?> · Standard <?= $t['standard'] ?> · Original <?= $t['original'] ?><br>
<?= $t['decisive'] ?> decisive of <?= $t['total'] ?> comparisons
<?php if($t['range']): ?><br>95% Wilson interval <?= $t['range'][0] ?>–<?= $t['range'][1] ?>%<?php endif; ?></div>
<?php endforeach; ?></div>
<p>These rates describe preferences. Repeated listeners and small samples limit the estimate. They cannot establish audio quality.</p>
<?php elseif($owner): ?><p>Clear the artist filter to see aggregate three-way comparisons.</p><?php endif; ?>
<h3>Reference WAV feedback</h3>
<p>Only current votes on retained WAVs count toward preference rates. Paused preferences are excluded.</p>
<div class="totals"><?php $outcomes=array_column($report['outcomes'],null,'basis');
foreach(['initial'=>'Original treatment','learned'=>'Used earlier feedback'] as $group=>$label):
    $row=$outcomes[$group]??[];$yes=(int)($row['preferred']??0);$no=(int)($row['avoided']??0); ?>
<div><strong><?= $label ?></strong><b><?= $rate($yes,$yes+$no) ?></b>
Preferred <?= $yes ?> · Avoided <?= $no ?><br><?= $yes+$no ?> votes across <?= (int)($row['generated']??0) ?> WAVs</div>
<?php endforeach; ?></div>
<?php foreach([
    'patterns'=>['Sound patterns',['family'=>'Sound','energy'=>'Energy','concern'=>'Concern','recipe'=>'Astra suggestion','reviewed'=>'Reviews','generated'=>'WAVs','adapted'=>'Adapted','preferred'=>'Preferred','avoided'=>'Avoided']],
    'users'=>['Active artists',['user_id'=>'Artist ID','dispatched'=>'Dispatched','reviewed'=>'Reviews','generated'=>'WAVs','adapted'=>'Adapted','last_at'=>'Latest UTC']]
] as $key=>[$title,$fields]): ?>
<h3><?= $title ?></h3>
<?php if(!$report[$key]): ?><p>No records yet.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><?php foreach($fields as $label): ?><th><?= $label ?></th><?php endforeach; ?></tr></thead>
<tbody><?php foreach($report[$key] as $r): ?><tr><?php foreach($fields as $field=>$label): ?><td>
<?php if($field==='user_id'): ?><a href="?artist=<?= (int)$r[$field] ?>">#<?= (int)$r[$field] ?></a>
<?php elseif($field==='last_at'): ?><?= gmdate('Y-m-d H:i',(int)$r[$field]) ?>
<?php else: ?><?= e((string)$r[$field]) ?><?php endif; ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
<?php endif;endforeach; ?>
<h3>Submission and asset history</h3>
<p>Times are UTC. Removed WAVs retain a usage receipt. Only the artist can read the private review or download the audio.</p>
<div class="table-wrap"><table><thead><tr><th>Review</th><th>Artist / track</th><th>Passage</th><th>Result</th><th>Reference WAV</th><th>Feedback source</th></tr></thead>
<tbody><?php foreach($report['history'] as $r): ?>
<tr><td>#<?= (int)$r['id'] ?><br><time><?= gmdate('Y-m-d H:i',(int)$r['created_at']) ?></time></td>
<td><a href="?artist=<?= (int)$r['user_id'] ?>">#<?= (int)$r['user_id'] ?></a> / #<?= (int)$r['track_id'] ?></td>
<td><?= e($r['variant']) ?> · <?= round($r['from_ms']/1000,2) ?>s + <?= round($r['frames']/48000,2) ?>s</td>
<td><?= e($r['state']) ?><br><?= e(implode(' · ',array_filter([$r['family'],$r['energy'],$r['concern'],$r['recipe']]))) ?></td>
<td><?php if($r['asset_id']): ?><?= e($r['applied']) ?> · <?= e($r['asset_id']) ?><br><?= gmdate('Y-m-d H:i',(int)$r['generated_at']) ?><?= $r['removed_at']?' · Removed':'' ?><?php else: ?>—<?php endif; ?></td>
<td><?= $r['learned_from']?'#'.(int)$r['learned_from']:'—' ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php if($report['more']): $last=end($report['history']); ?><a href="?artist=<?= $owner ?>&amp;before=<?= (int)$last['id'] ?>">Older records</a><?php endif; ?>
<?php endif; ?>
</section>
<?php require __DIR__.'/_footer.php'; ?>
