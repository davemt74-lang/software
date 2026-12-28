<?php
declare(strict_types=1);
if (!class_exists('Vp3CloudProcessV1', false) || !Vp3CloudProcessV1::canView() || !isset($rows)) {
    http_response_code(403);
    exit;
}
require_once dirname(__DIR__).'/includes/annotated-health-v1.php';
require_once dirname(__DIR__).'/includes/gmail-email-capture-schema-v1.php';
try {
    $annotationHealth = vp3_annotated_health_v1(db(), $rows);
} catch (Throwable) {
    echo '<p>Annotation health is unavailable. Check the database connection.</p>';
    return;
}
$versions = $annotationHealth['versions'];
$deviceCounts = $annotationHealth['devices'];
$policy = $annotationHealth['retention'];
?>
<div class="totals">
<?php foreach ($annotationHealth['checks'] as $label=>$ready): ?>
<span><?= e($label) ?> · <?= $ready ? 'Ready' : 'Unavailable' ?></span>
<?php endforeach; ?>
</div>
<?php if (in_array(false, $annotationHealth['checks'], true)): ?>
<p>Check Database Upgrade and database access before relying on missing results.</p>
<?php endif; ?>
<p>Browser Companion bundle <?= e($versions['bundled'] ?: 'unknown') ?> · Selected release <?= e($versions['offered'] ?: 'unavailable') ?> (<?= e($versions['channel']) ?>). <?= e($versions['package']) ?>. This checks release metadata and prerequisites only.</p>
<?php if ($versions['channel'] === 'managed' && version_compare($versions['offered'], $versions['bundled'], '<')): ?>
<p>The managed release is older than the bundle. New Settings features need a matching managed package.</p>
<?php endif; ?>
<?php if ($deviceCounts === null): ?>
<p>Active browser counts unavailable.</p>
<?php else: ?>
<p>Active browsers compared with the selected release</p>
<div class="totals">
<?php foreach (['current'=>'current','update_available'=>'older','ahead'=>'newer','unknown'=>'unverified'] as $key=>$label): ?>
<span><?= (int)$deviceCounts[$key] ?> <?= e($label) ?></span>
<?php endforeach; ?>
</div>
<?php endif; ?>
<p>In the recent process log, <?= (int)$annotationHealth['observed'] ?> requests used the annotation, research, live or search routes.
<?= (int)$annotationHealth['limited'] ?> returned HTTP 429 and <?= (int)$annotationHealth['failed'] ?> returned server errors.
Search below with the X-VP3-Request-ID value to inspect a request. This sample can exclude older requests.</p>
<p>CLI cleanup covers counters older than <?= (int)$policy['usage_hours'] ?> hours and eligible browser records that expired more than <?= (int)$policy['ephemeral_days'] ?> days ago. Recent searches require an explicit account. This check does not run cleanup or verify a schedule.</p>
