<?php
declare(strict_types=1);

function stem_library_date(mixed $seconds): string
{
    return gmdate('M j, Y · H:i',(int)$seconds).' UTC';
}

function stem_library_time(int $ms): string
{
    return sprintf('%d:%02d.%03d',intdiv($ms,60000),intdiv($ms,1000)%60,$ms%1000);
}

function stem_library_span(array $r): string
{
    $from=(int)$r['from_ms'];
    return stem_library_time($from).' – '.stem_library_time((int)($r['to_ms']??$from+round($r['frames']/48)));
}

function stem_learning_choice(array $d): string
{
    return ['accept'=>'Accepted','adjust'=>'Adjusted','reject'=>'Kept original'][$d['choice']];
}

function stem_learning_strength(array $d,int $amount): string
{
    return $d['issue']==='balance'&&$d['source']==='stem'?$amount.'% pan':number_format($amount/10,1).' dB';
}

function stem_library_heading(string $view,array $r): string
{
    return match($view){
        'decisions'=>stem_learning_choice($r['decision']).($r['comparison']['wav']?' · WAV copy':' · Comparison'),
        'inspections'=>'Local inspection · '.((int)$r['schema_version']===2?'Pattern screening included':'Technical'),
        'references'=>'Reference WAV · '.($r['removed_at']?'Removed':'Saved'),
        'listening'=>'Review #'.$r['id'].' · '.(['completed'=>'Analyzed','rejected'=>'Declined','sending'=>'Awaiting result',
            'preparing'=>'Preparing','not_sent'=>'Not sent','unusable'=>'No usable result','unconfirmed'=>'Unconfirmed'][$r['state']]??'Unknown')
    };
}

function stem_learning_controls(array $r,string $back): void
{
    $paused=!empty($r['decision']['paused'])||!empty($r['paused_at']);
    $undone=($r['decision']['status']??'')==='undone';
    $state=$undone?'Undone · excluded':($paused?'Paused':'Eligible for matching suggestions');
    ?>
    <details class="control"><summary>Learning · <?= $state ?></summary>
    <p><?= e(stem_learning_label($r)) ?></p>
    <form method="post" action="<?= e($back) ?>"><?= csrf_field() ?>
    <input type="hidden" name="kind" value="<?= isset($r['decision'])?'decisions':'references' ?>">
    <input type="hidden" name="id" value="<?= e((string)$r['id']) ?>">
    <input type="hidden" name="stamp" value="<?= e(stem_learning_stamp($r)) ?>">
    <div class="buttons">
      <?php if(!$undone): ?><button name="action" value="<?= $paused?'resume':'pause' ?>"><?= $paused?'Resume':'Pause' ?> learning</button><?php endif; ?>
      <button name="action" value="preview">Review matching reset</button>
    </div>
    <details><summary>Forget this preference</summary>
      <p>Stop using just this choice. Earlier matching choices can still apply. The past comparison or WAV remains available.</p>
      <button name="action" value="forget" class="danger">Confirm forget</button>
    </details>
    </form></details>
    <?php
}

const STEM_LEARNING_RECIPES=['center'=>'Narrow stereo','soften'=>'Soften treble','presence'=>'Lift treble','headroom'=>'Lower gain','neutral'=>'Preserve balance'];

function stem_learning_pattern(array $p,Closure $href): void
{
    ?>
    <article><span class="kicker"><?= isset($p['vote'])?'Reference preference':'Correction pattern' ?></span>
    <h2><?= e($p['title']) ?></h2>
    <?php if(isset($p['vote'])): ?>
      <p><?= $p['vote']===1?'Prefer':'Avoid' ?> · <?= e(STEM_LEARNING_RECIPES[$p['recipe']]??'Unknown') ?></p>
    <?php else: ?>
      <?php if($p['song']): ?><p><?= e($p['song']) ?></p><?php endif; ?>
      <div class="metrics"><div>Accepted<b><?= $p['accept'] ?></b></div><div>Adjusted<b><?= $p['adjust'] ?></b></div><div>Kept original<b><?= $p['reject'] ?></b></div></div>
      <?php if($p['amounts']): $pan=$p['unit']==='% pan'; ?>
      <p>Average strength you chose · <?= number_format(array_sum($p['amounts'])/count($p['amounts'])/($pan?1:10),1).' '.$p['unit'] ?></p>
      <?php else: ?><p>Keeping the original guides VP3 toward gentler corrections.</p><?php endif; ?>
    <?php endif; ?>
    <a href="<?= $href(['view'=>$p['view'],'item'=>$p['item']]) ?>">Review latest choice →</a></article>
    <?php
}

function stem_learning_passage(array $r,array $parents,Closure $href): void
{
    $recipes=STEM_LEARNING_RECIPES;
    ?>
    <p class="range"><?= e(stem_library_span($r)) ?> · <?= e($r['variant']) ?> · <?= e($r['model']) ?></p>
    <?php if($r['state']==='completed'): ?>
    <p><?= e(ucfirst($r['family']).' · '.$r['energy'].' energy · '.$r['concern']) ?></p>
    <p class="assessment"><?= e((string)$r['assessment']) ?></p>
    <p>Suggested treatment · <strong><?= e($recipes[$r['recipe']]??'Unknown') ?></strong></p>
    <?php else: ?><p>VP3 has no completed assessment for this request.</p><?php endif; ?>
    <?php if($r['asset_id']): ?>
    <section class="lineage"><h3>Reference WAV · <?= e($recipes[$r['applied']]??'Unknown') ?></h3>
    <p>Created from review #<?= (int)$r['id'] ?> · <?= e(stem_library_date($r['made_at'])) ?></p>
    <?php if($r['learned_from']): $parent=$parents[$r['learned_from']]??null; ?>
      <?php if($parent): ?>
      <p>VP3 used your earlier <?= $parent['recipe']===$r['applied']?'Prefer':'Avoid' ?> vote on
        <a href="<?= $href(['view'=>'listening','item'=>$parent['id']]) ?>"><?= e($parent['title']) ?> · #<?= (int)$parent['id'] ?></a>
        (<?= e(stem_library_span($parent)) ?>) for this sound and concern.</p>
      <?php else: ?><p>Previously guided by feedback. The source review is unavailable.</p><?php endif; ?>
    <?php else: ?><p>VP3 used the original suggestion without earlier feedback.</p><?php endif; ?>
    <?php if($r['removed_at']): ?><p>Removed <?= e(stem_library_date($r['removed_at'])) ?> · Receipt retained</p>
    <?php else: ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <button name="action" value="download">Download WAV</button></form>
    <?php if($r['feedback']): ?><p>Your vote · <?= (int)$r['feedback']===1?'Prefer':'Avoid' ?> <?= e($recipes[$r['applied']]??'') ?></p><?php endif; ?>
    <?php endif; ?>
    <a href="<?= $href(['view'=>'references','source'=>$r['id']]) ?>">See where this feedback was used →</a>
    </section>
    <?php endif; ?>
    <details><summary>Usage receipt</summary>
    <p>Review #<?= (int)$r['id'] ?> · <?= $r['sent_at']?'Dispatch attempted '.e(stem_library_date($r['sent_at'])):'No recorded dispatch' ?></p>
    <p>Selected passage SHA-256</p><code><?= e($r['input_sha256']) ?></code>
    <?php if($r['asset_id']): ?><p>WAV <?= e($r['asset_id']) ?> · SHA-256</p><code><?= e($r['output_sha256']) ?></code><?php endif; ?>
    </details>
    <?php
}

function stem_learning_decision(array $r,array $parents,Closure $href): void
{
    $d=$r['decision'];$p=$r['comparison'];
    $amount=static fn(int $n):string=>stem_learning_strength($d,$n);
    ?>
    <p class="range"><?= e(stem_library_time($p['from']).' – '.stem_library_time($p['to'])) ?> · <?= e($p['mode']) ?></p>
    <p><?= e(stem_learning_label($r)) ?></p>
    <div class="metrics">
    <?php if(isset($p['base'])): ?><div>Marker alone<b><?= $amount($p['base']) ?></b></div><?php endif; ?>
    <div>Suggested<b><?= $amount($p['suggested']) ?></b></div><div>Compared<b><?= $amount($d['amount']) ?></b></div></div>
    <?php if(isset($p['trial'])): ?>
    <p><?= $p['trial']['blind']?'Blind':'Labeled' ?> comparison · You chose the <?= e(['personal'=>'personalized version','standard'=>'standard version','original'=>'original'][$p['trial']['winner']]) ?>.</p>
    <?php foreach(['standard'=>'Standard','personal'=>'Personalized'] as $name=>$label): $reading=$p['trial'][$name]; ?>
    <p><?= $label ?> · <?= e((string)$reading['peak']) ?> dBFS peak · <?= e((string)$reading['rms']) ?> dB RMS</p>
    <?php endforeach; endif; ?>
    <?php if(!empty($p['suspended'])): ?><p>VP3 returned to the standard setting after three wins for it.</p><?php endif; ?>
    <?php if($d['status']==='forgotten'): ?><p>Forgotten · No future influence</p><?php endif; ?>
    <details><summary>Why this suggestion?</summary>
    <p><?= e($r['source_key']) ?> · Marker #<?= 1+(int)$r['marker_no'] ?> · <?= e(stem_library_span($r)) ?></p>
    <p><?= $p['based_on']?'VP3 used the matching choices below. Recent choices carried more weight. Choices for this song counted twice.':'VP3 used this marker alone. No earlier choice influenced the suggestion.' ?></p>
    <?php foreach($p['based_on'] as $link): $parent=$parents[$link]??null; ?>
    <?php if($parent): ?>
      <p><a href="<?= $href(['view'=>'decisions','item'=>$link]) ?>"><?= e($parent['title']) ?> · <?= e(stem_library_date($parent['created_at'])) ?></a>
        · <?= e(stem_learning_choice($parent)) ?> · <?= e(stem_learning_strength($parent,$parent['amount'])) ?>
        <?= $parent['status']!=='active'?' · Now '.e($parent['status']):(!empty($parent['paused'])?' · Now paused':'') ?></p>
    <?php else: ?><p>Earlier choice unavailable.</p><?php endif; ?>
    <?php endforeach; ?>
    <a href="<?= $href(['view'=>'inspections','item'=>$r['run_id']]) ?>">View source inspection →</a>
    </details>
    <details><summary>Comparison and fingerprints</summary>
    <?php foreach(['before'=>'Original','after'=>'Preview'] as $k=>$label): $m=$p[$k]; ?>
    <p><?= $label ?> · <?= e((string)$m['peak']) ?> dBFS peak · <?= e((string)$m['rms']) ?> dB RMS · <?= (int)$m['full'] ?> full-scale samples</p>
    <?php endforeach; ?>
    <p><?= $d['source']==='mix'?'Mix settings':'Source' ?> SHA-256</p><code><?= e($r['fingerprint']) ?></code>
    <?php if($p['wav']): ?><p>Local WAV copy · SHA-256 · Audio stays on your device.</p><code><?= e($p['wav']) ?></code><?php endif; ?>
    </details>
    <?php
}

function stem_learning_inspection(array $r,Closure $href): void
{
    ?>
    <div class="metrics"><div>Sources<b><?= (int)$r['source_count'] ?></b></div><div>Findings<b><?= (int)$r['finding_count'] ?></b></div>
    <div>Skipped<b><?= (int)$r['skipped'] ?></b></div></div>
    <?php if(!$r['current']): ?><p>Earlier recording revision. Open Studio to compare with the current song.</p><?php endif; ?>
    <?php if(!isset($r['receipts'])): ?><a href="<?= $href(['view'=>'inspections','item'=>$r['id']]) ?>">View findings and receipts →</a>
    <?php else: ?>
    <?php foreach($r['sources']??[] as $s): ?>
    <details><summary><?= e(ucfirst($s['key'])) ?> · <?= e(stem_library_time((int)$s['duration'])) ?></summary>
    <p>Peak <?= e((string)($s['peak']??'—')) ?> dBFS · Loudness <?= e((string)($s['lufs']??'—')) ?> LUFS</p>
    <?php foreach($s['events'] as $event): ?><p><?= e(stem_library_time($event['from']).' – '.stem_library_time($event['to'])) ?> · <?= e($event['code']) ?></p><?php endforeach; ?>
    <?php if(isset($s['origin'])): ?><p>Local screening · <?= $s['origin']['score']===null?'Inconclusive':((int)$s['origin']['score']/10).' / 100 pattern similarity' ?>. This cannot establish authorship or AI use.</p><?php endif; ?>
    </details>
    <?php endforeach; ?>
    <details><summary>Export receipts · <?= count($r['receipts']) ?></summary>
    <?php foreach($r['receipts'] as $receipt): $doc=json_decode($receipt['evidence_json'],true); ?>
    <p><?= ($doc['scope']??'')==='production'?'Private production record':'Inspection summary' ?> · <?= e(stem_library_date($receipt['created_at'])) ?></p>
    <code><?= e($doc['sha256']??'Unavailable') ?></code><?php endforeach; ?>
    </details>
    <?php endif;
}
