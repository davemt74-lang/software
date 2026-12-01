<?php
declare(strict_types=1);
$prSummaryConfig=['owner_key'=>(string)current_user()['id'],'csrf'=>csrf_token(),'endpoint'=>url('/api/agent-development-github-v1.php'),'tracker_url'=>url('/admin/agent-development.php?view=prs')];
?>
<link rel="stylesheet" href="<?= e(url('/admin/agent-development-prs-v1.css?v='.substr(hash_file('sha256',__DIR__.'/agent-development-prs-v1.css'),0,12))) ?>">
<section class="admin-card pr-dashboard-summary" aria-labelledby="pr-dashboard-heading" data-pr-dashboard-summary>
  <header class="pr-heading"><div><span class="eyebrow">Development</span><h2 id="pr-dashboard-heading">GitHub progress</h2></div><a class="button" href="<?= e(url('/admin/agent-development.php?view=prs')) ?>">Open PR tracker</a></header>
  <p class="pr-muted" role="status" data-pr-summary-status>Reading the GitHub connection…</p>
  <div class="pr-summary-rows" data-pr-summary-rows></div>
</section>
<script>window.VP3_DEV_PR_SUMMARY_V1=<?= json_encode($prSummaryConfig,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= e(url('/admin/agent-development-prs-summary-v1.js?v='.substr(hash_file('sha256',__DIR__.'/agent-development-prs-summary-v1.js'),0,12))) ?>" defer></script>
