<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';require_login();
require_once dirname(__DIR__).'/includes/admin-github-connection-status-v1.php';
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
$actor=current_user();try{$actor=vp3_admin_github_status_actor_v1(db(),$actor);}catch(Throwable){http_response_code(403);exit('Current administrator access required.');}
$adminTitle='GitHub connection status';$adminActive='connections';require __DIR__.'/_header.php';
?>
<link rel="stylesheet" href="<?= e(url('/github-workspace-v1.css')) ?>">
<section class="panel github-settings" data-github-connection-status>
<a href="<?= e(url('/admin/connections.php')) ?>">← Connections</a><h2>GitHub connection status by user</h2>
<p>Saved connection status only. Each user's GitHub dashboard stays private. Sharing is not enabled.</p>
<button class="button" type="button" data-github-admin-refresh>Refresh status</button><p role="status" aria-live="polite" data-github-admin-status>Reading connection status…</p>
<div class="github-admin-status-rows" data-github-admin-users></div><div class="github-dashboard-pagination"><button class="button" type="button" data-github-admin-prev disabled>Previous users</button><span data-github-admin-page>User page 1</span><button class="button" type="button" data-github-admin-next disabled>Next users</button></div>
</section>
<script>window.VP3_GITHUB_CONNECTION_STATUS_V1=<?= json_encode(['owner_key'=>(string)$actor['id'],'csrf'=>csrf_token(),'endpoint'=>url('/api/admin-github-connection-status-v1.php')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= e(url('/github-project-dashboard-v1.js?v='.substr(hash_file('sha256',dirname(__DIR__).'/github-project-dashboard-v1.js'),0,12))) ?>" defer></script>
<?php require __DIR__.'/_footer.php'; ?>
