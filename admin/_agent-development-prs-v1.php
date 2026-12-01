<?php
declare(strict_types=1);
$trackerConfig=['owner_key'=>(string)$owner,'csrf'=>csrf_token(),'endpoint'=>url('/api/agent-development-github-v1.php')];
?>
<section class="vp3-pr-tracker" aria-labelledby="pr-heading">
  <header class="pr-heading"><div><span class="eyebrow">Agent Development</span><h2 id="pr-heading">Pull requests</h2><p>Follow the current revision, its checks and your coding specialist’s work.</p></div><button class="button" type="button" data-pr-refresh>Refresh</button></header>
  <div class="pr-status" role="status" aria-live="polite" data-pr-status>Loading the GitHub connection…</div>
  <div class="pr-native" data-pr-native></div>
  <details class="admin-card pr-connection" data-pr-connection><summary>GitHub connection</summary>
    <form data-pr-settings autocomplete="off">
      <label>Repository<input name="repository" placeholder="owner/repository" value="davemt74-lang/software" maxlength="140" required></label>
      <label>Read-only GitHub token<input name="token" type="password" autocomplete="new-password" maxlength="500" placeholder="Leave blank to keep the saved connection"></label>
      <p>For this repository, enable read access to Metadata, Pull requests, Checks, Actions and Commit statuses. The token stays encrypted on the server and is never returned to this page.</p>
      <label>Watched PR numbers<input name="watched" placeholder="1008, 1011, 1012" maxlength="220" inputmode="numeric"></label>
      <p>Watched pull requests stay available after they merge.</p>
      <div class="pr-actions"><button class="button primary" type="submit">Save connection</button><button class="button" type="button" data-pr-disconnect>Disconnect</button><span data-pr-login></span></div>
    </form>
  </details>
  <div class="pr-controls"><label>View<select data-pr-scope><option value="open">Open pull requests</option><option value="watched">Watched pull requests</option></select></label><label class="pr-checkbox"><input type="checkbox" data-pr-mine checked>Created by my GitHub account</label><button type="button" class="button" data-pr-pause>Pause updates</button><span data-pr-updated></span></div>
  <div class="pr-stats" data-pr-stats></div>
  <p class="pr-muted">Progress is the number of discovered checks that have finished. Jobs can appear as workflows start; this is not a time estimate. “Checks passed” does not replace GitHub’s merge rules.</p>
  <div class="pr-cards" data-pr-cards></div>
  <div class="pr-pagination"><button class="button" type="button" data-pr-prev disabled>Previous</button><span data-pr-page>Page 1</span><button class="button" type="button" data-pr-next disabled>Next page</button></div>
  <section class="admin-card pr-investigation" data-pr-investigation hidden aria-labelledby="pr-investigation-heading">
    <h3 id="pr-investigation-heading">Review with the Development specialist</h3><p data-pr-draft-mode></p>
    <form method="post" action="<?= e(url('/admin/agent-development.php')) ?>" data-pr-native-form>
      <?= csrf_field() ?><input type="hidden" name="action" value="create"><input type="hidden" name="epoch" value="0">
      <label>Investigation request<textarea name="request" maxlength="1500" rows="10" required></textarea></label>
      <p>This uses the existing revision queue, specialist access, configured worker base and staging review. Preparing this draft creates no coding job.</p>
      <div class="pr-actions"><button class="button primary" type="submit" data-pr-submit>Submit reviewed request</button><button class="button" type="button" data-pr-close-draft>Keep draft and close</button></div>
    </form>
  </section>
</section>
<script>window.VP3_DEV_PR_TRACKER_V1=<?= json_encode($trackerConfig,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= e(url('/admin/agent-development-prs-v1.js?v='.substr(hash_file('sha256',__DIR__.'/agent-development-prs-v1.js'),0,12))) ?>" defer></script>
