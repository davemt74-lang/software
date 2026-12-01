<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/admin-music-summary-v1.php';
$adminMusic=vp3_admin_music_summary_v1($pdo,current_user());
?>
<section class="admin-dashboard-card" aria-labelledby="adminMusicTitle" data-admin-music-state="<?= e($adminMusic['state']) ?>">
  <div class="admin-dashboard-card-head"><div><h3 id="adminMusicTitle">Music &amp; listening</h3><p>All retained audience measurements across VP3 and connected artist sites.</p></div><?php if($adminMusic['state']!=='restricted'&&has_permission('listening.view')): ?><a class="btn button-small" href="<?= e(url('/admin/listening.php#musicListeningTotals')) ?>">Listening Analytics</a><?php endif; ?></div>
  <?php if($adminMusic['state']!=='ready'): ?>
    <p role="status"><?= e($adminMusic['message']) ?></p>
  <?php else: $adminMusicReport=$adminMusic['report'];$adminMusicTotals=$adminMusicReport['summary']; ?>
    <div class="admin-kpi-grid" aria-label="Music listening totals">
      <article class="admin-kpi"><div class="admin-kpi-head"><span>Qualified listens</span><span>10+ seconds</span></div><strong><?= number_format($adminMusicTotals['qualified_plays']) ?></strong><small>Sessions with at least 10 seconds of accepted playback</small></article>
      <article class="admin-kpi"><div class="admin-kpi-head"><span>Listening time</span><span>Measured</span></div><strong><?= e(vp3_admin_music_duration_v1($adminMusicTotals['listening_ms'])) ?></strong><small>Accepted playback across available sources</small></article>
      <article class="admin-kpi"><div class="admin-kpi-head"><span>Playback starts</span><span>Confirmed</span></div><strong><?= number_format($adminMusicTotals['starts']) ?></strong><small><?= number_format($adminMusicTotals['playback_requests']) ?> playback requests; requests may never start</small></article>
      <article class="admin-kpi"><div class="admin-kpi-head"><span>Completed plays</span><span>80% played</span></div><strong><?= number_format($adminMusicTotals['completed_plays']) ?></strong><small><?= $adminMusicTotals['completion_percent']===null?'No starts with a known duration':e((string)$adminMusicTotals['completion_percent']).'% of starts with a known duration' ?></small></article>
    </div>
    <div class="admin-dashboard-grid">
      <div>
        <h4>Listening sources</h4>
        <?php foreach(['native'=>'VP3 Player','provider'=>'Connected artist sites'] as $adminMusicChannel=>$adminMusicLabel): $adminMusicSource=$adminMusicReport['channels'][$adminMusicChannel]; ?>
          <div class="admin-activity-row"><div><strong><?= e($adminMusicLabel) ?></strong><small><?= $adminMusicSource===null?'Measurements unavailable':number_format($adminMusicSource['qualified_plays']).' listens · '.e(vp3_admin_music_duration_v1($adminMusicSource['listening_ms'])) ?></small></div></div>
        <?php endforeach; ?>
      </div>
      <div>
        <h4>Top artist workspaces</h4>
        <?php foreach($adminMusicReport['groups']['rows'] as $adminMusicWorkspace): ?>
          <div class="admin-activity-row"><div><strong><?= e($adminMusicWorkspace['workspace_name']) ?></strong><small><?= number_format($adminMusicWorkspace['metrics']['qualified_plays']) ?> listens · <?= e(vp3_admin_music_duration_v1($adminMusicWorkspace['metrics']['listening_ms'])) ?></small></div></div>
        <?php endforeach; ?>
        <?php if(!$adminMusicReport['groups']['rows']): ?><p>No artist workspaces yet.</p><?php endif; ?>
      </div>
    </div>
    <p>Known owner previews, private listening and tests are excluded. Deleted or untracked history is unknown; unique people are not measured.</p>
    <?php if($adminMusicReport['coverage']['missing_sources']): ?><p role="status">Partial coverage: <?= e(implode(', ',$adminMusicReport['coverage']['missing_sources'])) ?> measurements are unavailable. Totals cover the available sources.</p><?php endif; ?>
    <?php if($adminMusicReport['coverage']['ongoing_sessions']): ?><p>Active-session totals are provisional until later playback is accepted.</p><?php endif; ?>
    <details><summary>Measurement coverage</summary><?php foreach($adminMusicReport['coverage']['notes'] as $adminMusicNote): ?><p><?= e($adminMusicNote) ?></p><?php endforeach; ?></details>
    <p><small>Updated <?= e($adminMusicReport['snapshot_at']) ?> · Music earnings and payments: not configured.</small></p>
  <?php endif; ?>
</section>
