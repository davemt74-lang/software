<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_permission('account.access');
require_once __DIR__.'/includes/connected-site-directory-v1.php';
header('Cache-Control: no-store, private');
$pdo = db();
$user = current_user();
if (!$pdo || !$user) redirect(url('/login.php'));
vp3_connected_sites_ensure_schema_v100($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf() || !empty($user['participant_id']) || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)) {
        flash('error', 'Session expired. Please try again.');
    } else {
        try {
            $id = filter_var($_POST['connection_id'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$id) throw new RuntimeException('Invalid grant.');
            vp3_connected_site_revoke_v100($pdo, (int)$user['id'], $id);
            flash('notice', 'Disconnected. Future access to VP3 has been revoked.');
        } catch (Throwable $e) {
            flash('error', 'Could not disconnect this site. Refresh the list and try again.');
        }
    }
    redirect(url('/connected-sites.php'));
}
$directory = vp3_connected_site_directory_v1($pdo, $user);
$memberHeaderUser = $user;
$memberHeaderTitle = 'Connected Sites';
$memberHeaderSubtitle = 'Manage the sites linked to your VP3 account.';
$memberHeaderActions = '<a class="account-shell-button" href="'.e(url('/account.php#connected-sites')).'">My Account</a>';
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>VP3 | Connected Sites</title>
  <link rel="stylesheet" href="<?=e(url('/chat.css?v=82'))?>">
  <link rel="stylesheet" href="<?=e(url('/account.css?v=account-light-20260904'))?>">
  <style>
    .site-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),1fr));gap:16px}
    .site-list article{display:flex;flex-direction:column;min-width:0;gap:12px;padding:20px;border:1px solid #d8dde3;border-radius:14px;overflow-wrap:anywhere;scroll-margin:16px}
    .site-list article:target{outline:2px solid #47556a;outline-offset:2px}
    .site-list .site-label{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;font-size:12px;color:#59636e}
    .site-label span{color:#465362;background:#eef1f4;border-radius:24px;padding:5px 10px;font-weight:650}
    .site-label span.linked{color:#176044;background:#e6f5ec}
    .site-list h2{margin:0;font-size:20px;letter-spacing:-.02em}
    .site-list p,.site-list ul{margin:0;line-height:1.5;font-size:14px;color:#4b5563}
    .site-list .site-note{padding:10px;background:#f4f5f7;border-radius:8px;font-size:13px}
    .site-list .site-record{display:grid;gap:6px;border-top:1px solid #e4e7eb;padding-top:12px;font-size:14px;min-width:0}
    .site-list .site-record p{font-size:13px}
    .site-list ul{display:flex;flex-wrap:wrap;gap:4px;list-style:none;padding:0}
    .site-list li{padding:4px 7px;background:#eef1f4;border-radius:6px;font-size:12px}
    .site-list .account-shell-button{font-size:13px;min-height:40px;cursor:pointer}
    .site-list a.account-shell-button{align-self:flex-start;margin-top:auto;background:#1c2431;color:white}
    .site-list a.account-shell-button:hover{background:#39465a}
  </style>
</head>
<body>
<div class="chat-app">
  <?php $workspaceSidebarUser=$user; $workspaceSidebarActive='account'; require __DIR__.'/includes/workspace-sidebar-v82.php'; ?>
  <div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
  <main class="chat-main account-chat-main">
    <?php require __DIR__.'/includes/member-header.php'; ?>
    <section class="account-canvas">
      <div class="account-canvas-inner">
        <section class="account-panel">
          <div class="account-panel-head">
            <span>Security &amp; access</span>
            <h1>Connected Sites</h1>
            <p>Manage paired sites in Agent Chat. Review or revoke access for apps that use your VP3 identity here.</p>
          </div>
          <?php if ($notice=flash('notice')): ?><div class="account-alert success" role="status"><?=e($notice)?></div><?php endif ?>
          <?php if ($error=flash('error')): ?><div class="account-alert error" role="alert"><?=e($error)?></div><?php endif ?>
          <div class="site-list">
            <?php foreach ($directory as $key=>$site): ?>
              <article id="<?=e($key)?>">
                <div class="site-label"><?=e($site['type'])?><span class="<?=$site['count']?'linked':''?>"><?=e($site['status'])?></span></div>
                <h2><?=e($site['name'])?></h2>
                <p><?=e($site['description'])?></p>
                <?php if ($site['note']): ?><p class="site-note"><?=e($site['note'])?></p><?php endif ?>
                <?php foreach ($site['records'] as $row): ?>
                  <div class="site-record">
                    <?php if ($site['pairing']): ?>
                      <strong><?=e((string)($row['agentName'] ?: $row['label']))?></strong>
                      <p><?=e((string)$row['origin'])?><br>Paired <?=e((string)$row['createdAt'])?></p>
                    <?php else: ?>
                      <p><?=$row['status']==='pending'?'Pending':'Connected'?> <?=e((string)$row['connected_at'])?>
                        <?php if ($row['last_used_at']): ?> · Last used <?=e((string)$row['last_used_at'])?><?php endif ?>
                        <?php if ($row['revoked_at']): ?> · Revoked <?=e((string)$row['revoked_at'])?><?php endif ?>
                      </p>
                    <?php endif ?>
                    <?php if ($row['scopes']): ?>
                      <ul aria-label="Permissions">
                        <?php foreach ($row['scopes'] as $scope): ?><li><?=e((string)$scope)?></li><?php endforeach ?>
                      </ul>
                    <?php endif ?>
                    <?php if (!$site['pairing'] && in_array($row['status'],['active','pending'],true)): ?>
                      <form method="post" onsubmit="return confirm('Revoke this site’s future access to VP3?')">
                        <?=csrf_field()?>
                        <input type="hidden" name="connection_id" value="<?=(int)$row['id']?>">
                        <button class="account-shell-button" type="submit">Disconnect <?=e($site['name'])?></button>
                      </form>
                    <?php endif ?>
                  </div>
                <?php endforeach ?>
                <?php if ($site['url']): ?>
                  <a class="account-shell-button" href="<?=e($site['url'])?>" rel="noreferrer noopener"><?=e($site['action'])?></a>
                <?php endif ?>
                <?php if ($key==='fitness' && $site['count']): ?>
                  <a class="account-shell-button" href="<?=e(url('/fitness-specialist.php'))?>">Reports &amp; consent</a>
                <?php endif ?>
              </article>
            <?php endforeach ?>
          </div>
        </section>
      </div>
    </section>
  </main>
</div>
</body>
</html>
