<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_login();

$adminTitle = $adminTitle ?? 'Dashboard';
$adminActive = $adminActive ?? '';
$adminCanvasMode = !empty($adminCanvasMode);
$user = current_user();
$siteBrandName = 'VP3';
$adminRoleSummary = implode(' · ', user_role_labels($user));
$notice = flash('notice');
$errorNotice = flash('error');
$adminNotificationCount = notification_unread_count($user);
$adminNotifications = notification_recent($user, 6);
$adminUnreadMessages = 0;
if (has_permission('messages.manage') && db()) {
    try { $adminUnreadMessages = (int)db()->query('SELECT COUNT(*) FROM contact_messages WHERE is_read=0')->fetchColumn(); } catch (Throwable $e) {}
}
$adminCrmNew = 0;
$adminCrmVisible = function_exists('crm_v180_can_manage') && crm_v180_can_manage($user);
if ($adminCrmVisible && function_exists('crm_v180_schema_ready') && crm_v180_schema_ready() && db()) {
    try { $adminCrmNew = (int)db()->query("SELECT COUNT(*) FROM crm_leads WHERE stage='new'")->fetchColumn(); } catch (Throwable $e) {}
}
$isArtistAdmin = user_has_role('artist', $user);
$adminUserMenuLinks=[];
if(has_permission('account.access',$user))$adminUserMenuLinks[]=['label'=>'Account settings','url'=>url('/account.php'),'group'=>'account'];
if(has_permission('admin.access',$user))$adminUserMenuLinks[]=['label'=>'Admin dashboard','url'=>url('/admin/index.php'),'group'=>'admin'];
if(has_permission('users.manage',$user))$adminUserMenuLinks[]=['label'=>'Users and access','url'=>url('/admin/users.php'),'group'=>'admin'];
if(has_permission('ai.manage',$user))$adminUserMenuLinks[]=['label'=>'AI and API settings','url'=>url('/admin/ai.php'),'group'=>'admin'];
$adminUserMenuLinks[]=['label'=>'Sign out','url'=>url('/logout.php'),'group'=>'session','danger'=>true];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#f4f5f7">
<title><?= e($adminTitle) ?> | <?= e($siteBrandName) ?> Admin</title>
<link rel="stylesheet" href="<?= e(url('/admin/admin.css?v=79')) ?>">
<link data-admin-tech-theme rel="stylesheet" href="<?= e(url('/admin/admin-tech.css?v=admin-operating-center-20260907')) ?>">
<link rel="stylesheet" href="<?= e(url('/site-branding.css?v=1')) ?>">
<link rel="stylesheet" href="<?= e(url('/admin/admin-header-standard-v1.css?v='.substr(hash_file('sha256',__DIR__.'/admin-header-standard-v1.css'),0,12))) ?>">
<link rel="stylesheet" href="<?= e(url('/admin/admin-agent-v1.css?v='.substr(hash_file('sha256',__DIR__.'/admin-agent-v1.css'),0,12))) ?>">
<?php require_once dirname(__DIR__).'/includes/browser-usage-assets-v1.php'; ?>
</head>
<body class="<?= $adminCanvasMode ? 'admin-canvas-mode' : '' ?>"<?= defined('VP3_SPECIALIST_USAGE_READ_ONLY') && VP3_SPECIALIST_USAGE_READ_ONLY === true ? ' data-specialist-usage-read-only="true"' : '' ?>>

<div class="admin-sidebar-backdrop" id="adminSidebarBackdrop"></div>

<div class="admin-layout<?= $adminCanvasMode ? ' admin-layout-canvas' : '' ?>">
  <aside class="admin-sidebar" id="adminSidebar">
    <div class="admin-sidebar-head">
      <a class="admin-brand" href="<?= e(url('/admin/index.php')) ?>" aria-label="VP3">VP3</a>
      <button class="admin-sidebar-close" id="adminSidebarClose" type="button" aria-label="Close navigation">×</button>
    </div>

    <nav class="admin-navigation admin-accordion-navigation" aria-label="Admin navigation">
      <section class="admin-nav-group" data-admin-nav-group="overview" data-admin-nav-default="open">
        <button class="admin-nav-group-toggle" type="button" aria-expanded="true" aria-controls="admin-nav-overview"><span>Overview</span><span class="admin-nav-group-chevron">⌄</span></button>
        <div class="admin-nav-group-links" id="admin-nav-overview">
          <?php if (has_permission('admin.access')): ?><a class="<?= $adminActive === 'dashboard' ? 'active' : '' ?>" href="<?= e(url('/admin/index.php')) ?>"><span>Dashboard</span></a><?php endif; ?>
          <?php if (method_exists('Vp3CloudProcessV1','canView') && Vp3CloudProcessV1::canView()): ?><a class="<?= $adminActive === 'cloud-processes' ? 'active' : '' ?>" href="<?= e(url('/admin/process-debug-v1.php')) ?>"><span>Cloud processes</span></a><?php endif; ?>
        </div>
      </section>

      <section class="admin-nav-group" data-admin-nav-group="operations" data-admin-nav-default="open">
        <button class="admin-nav-group-toggle" type="button" aria-expanded="true" aria-controls="admin-nav-operations"><span>Operations</span><span class="admin-nav-group-chevron">⌄</span></button>
        <div class="admin-nav-group-links" id="admin-nav-operations">
          <?php if (has_permission('knowledge.manage')): ?><a class="<?= $adminActive === 'knowledge' ? 'active' : '' ?>" href="<?= e(url('/admin/knowledge.php')) ?>"><span>Knowledge</span></a><?php endif; ?>
          <?php if ($adminCrmVisible): ?><a class="<?= $adminActive === 'crm' ? 'active' : '' ?>" href="<?= e(url('/admin/crm.php')) ?>"><span>Book Demo CRM</span><?php if ($adminCrmNew > 0): ?><span class="admin-nav-count"><?= $adminCrmNew > 99 ? '99+' : (int)$adminCrmNew ?></span><?php endif; ?></a><?php endif; ?>
          <?php if (has_permission('messages.manage')): ?><a class="<?= $adminActive === 'messages' ? 'active' : '' ?>" href="<?= e(url('/admin/messages.php')) ?>"><span>Messages</span><?php if ($adminUnreadMessages > 0): ?><span class="admin-nav-count"><?= $adminUnreadMessages > 99 ? '99+' : (int)$adminUnreadMessages ?></span><?php endif; ?></a><?php endif; ?>
        </div>
      </section>

      <section class="admin-nav-group" data-admin-nav-group="accounts-revenue" data-admin-nav-default="open">
        <button class="admin-nav-group-toggle" type="button" aria-expanded="true" aria-controls="admin-nav-accounts-revenue"><span>Accounts &amp; Revenue</span><span class="admin-nav-group-chevron">⌄</span></button>
        <div class="admin-nav-group-links" id="admin-nav-accounts-revenue">
          <?php if (has_permission('users.manage')): ?>
            <a class="<?= $adminActive === 'users' ? 'active' : '' ?>" href="<?= e(url('/admin/users.php')) ?>"><span>Users</span></a>
            <a class="<?= $adminActive === 'packages' ? 'active' : '' ?>" href="<?= e(url('/admin/packages.php')) ?>"><span>Packages</span></a>
            <?php if(subscription_is_internal_admin($user)):?><a class="<?= $adminActive === 'advertising' ? 'active' : '' ?>" href="<?= e(url('/admin/advertising.php')) ?>"><span>Advertising</span></a><a class="<?= $adminActive === 'specialists' ? 'active' : '' ?>" href="<?= e(url('/admin/specialists.php')) ?>"><span>Specialists</span></a><?php endif;?>
            <a class="<?= $adminActive === 'billing' ? 'active' : '' ?>" href="<?= e(url('/admin/billing.php')) ?>"><span>Billing</span></a>
            <?php if(subscription_is_internal_admin($user)):?><a href="<?= e(url('/chat.php?hardware_store=1&hardware_store_tab=catalog')) ?>"><span>VP3 Store</span></a><?php endif;?>
            <a class="<?= $adminActive === 'phone' ? 'active' : '' ?>" href="<?= e(url('/admin/phone.php')) ?>"><span>Phone &amp; Messaging</span></a>
            <a class="<?= $adminActive === 'profile-calls' ? 'active' : '' ?>" href="<?= e(url('/admin/profile-calls.php')) ?>"><span>Profile voice &amp; video</span></a>
          <?php endif; ?>
        </div>
      </section>

      <section class="admin-nav-group" data-admin-nav-group="ai-platform" data-admin-nav-default="open">
        <button class="admin-nav-group-toggle" type="button" aria-expanded="true" aria-controls="admin-nav-ai-platform"><span>AI &amp; Platform</span><span class="admin-nav-group-chevron">⌄</span></button>
        <div class="admin-nav-group-links" id="admin-nav-ai-platform">
          <?php if (in_array('admin', $user['roles'] ?? [], true)): ?><a class="<?= $adminActive === 'connections' ? 'active' : '' ?>" href="<?= e(url('/admin/connections.php')) ?>"><span>Connections</span></a><?php endif; ?>
          <?php if (user_has_role('admin', $user)): ?><a class="<?= $adminActive === 'agent-development' ? 'active' : '' ?>" href="<?= e(url('/admin/agent-development.php')) ?>"><span>Agent Development</span></a><?php endif; ?>
          <?php if (has_permission('ai.manage')): ?>
            <a class="<?= $adminActive === 'ai' ? 'active' : '' ?>" href="<?= e(url('/admin/ai.php')) ?>"><span>AI / API</span></a>
            <a class="<?= $adminActive === 'profile-speech' ? 'active' : '' ?>" href="<?= e(url('/admin/profile-speech.php')) ?>"><span>Profile speech</span></a>
            <a class="<?= $adminActive === 'ai-data-usage' ? 'active' : '' ?>" href="<?= e(url('/admin/ai-data-usage-v236.php')) ?>"><span>AI Data Usage</span></a>
            <a class="<?= $adminActive === 'webmcp' ? 'active' : '' ?>" href="<?= e(url('/admin/webmcp.php')) ?>"><span>WebMCP</span></a>
          <?php endif; ?>
          <?php if (has_permission('users.manage')): ?>
            <a class="<?= $adminActive === 'release-command-center' ? 'active' : '' ?>" href="<?= e(url('/admin/release-command-center.php')) ?>"><span>Release Command Center</span></a>
            <a class="<?= $adminActive === 'homeserver' ? 'active' : '' ?>" href="<?= e(url('/admin/homeserver.php')) ?>"><span>Client Releases</span></a>
          <?php endif; ?>
        </div>
      </section>

      <section class="admin-nav-group" data-admin-nav-group="profile" data-admin-nav-default="open">
        <button class="admin-nav-group-toggle" type="button" aria-expanded="true" aria-controls="admin-nav-profile"><span>Profile</span><span class="admin-nav-group-chevron">⌄</span></button>
        <div class="admin-nav-group-links" id="admin-nav-profile">
          <?php if (has_permission('profile.manage')): ?><a class="<?= $adminActive === 'profile' ? 'active' : '' ?>" href="<?= e(url('/admin/profile.php')) ?>"><span>Artist / Links</span></a><?php endif; ?>
        </div>
      </section>

      <section class="admin-nav-group admin-nav-group-music" data-admin-nav-group="music" data-admin-nav-default="closed">
        <button class="admin-nav-group-toggle" type="button" aria-expanded="false" aria-controls="admin-nav-music"><span>Music</span><span class="admin-nav-group-chevron">⌄</span></button>
        <div class="admin-nav-group-links" id="admin-nav-music" hidden>
          <?php if (user_has_role('admin',$user)): ?><a class="<?= $adminActive === 'soundbase' ? 'active' : '' ?>" href="<?= e(url('/admin/stem-soundbase.php')) ?>"><span>VP3 Soundbase</span></a><?php endif; ?>
          <?php if ($isArtistAdmin && has_permission('admin.access')): ?><a class="<?= $adminActive === 'artist-workspace' ? 'active' : '' ?>" href="<?= e(url('/admin/artist.php')) ?>"><span>Artist Workspace</span></a><?php endif; ?>
          <?php if (has_permission('shows.manage')): ?><a class="<?= $adminActive === 'shows' ? 'active' : '' ?>" href="<?= e(url($isArtistAdmin?'/admin/artist-shows.php':'/admin/shows.php')) ?>"><span>Shows</span></a><?php endif; ?>
          <?php if (has_permission('photos.manage')): ?><a class="<?= $adminActive === 'photos' ? 'active' : '' ?>" href="<?= e(url($isArtistAdmin?'/admin/artist-media.php':'/admin/photos.php')) ?>"><span>Photos</span></a><?php endif; ?>
          <?php if (has_permission('merch.manage')): ?><a class="<?= $adminActive === 'merch' ? 'active' : '' ?>" href="<?= e(url('/admin/merch.php')) ?>"><span>Merch</span></a><?php endif; ?>
          <?php if (has_permission('posts.manage')): ?><a class="<?= $adminActive === 'posts' ? 'active' : '' ?>" href="<?= e(url($isArtistAdmin?'/admin/artist-posts.php':'/admin/posts.php')) ?>"><span>Posts</span></a><?php endif; ?>
          <?php if (has_permission('tracks.manage')): ?><a class="<?= $adminActive === 'tracks' ? 'active' : '' ?>" href="<?= e(url('/admin/tracks.php')) ?>"><span>Tracks</span></a><?php endif; ?>
          <?php if (has_permission('albums.manage')): ?><a class="<?= $adminActive === 'albums' ? 'active' : '' ?>" href="<?= e(url('/admin/albums.php')) ?>"><span>Albums</span></a><?php endif; ?>
          <?php if (permission_v105_has('release.manage')): ?><a class="<?= $adminActive === 'releases' ? 'active' : '' ?>" href="<?= e(url('/admin/releases.php')) ?>"><span>Release Calendar</span></a><?php endif; ?>
          <?php if (permission_v105_has('credits.manage') || has_permission('producer.access') || has_permission('tracks.manage')): ?><a class="<?= $adminActive === 'credits' ? 'active' : '' ?>" href="<?= e(url('/admin/credits.php')) ?>"><span>Credits Graph</span></a><?php endif; ?>
          <?php if (has_permission('producer.access')): ?><a class="<?= $adminActive === 'producer-tracks' ? 'active' : '' ?>" href="<?= e(url('/admin/producer-tracks.php')) ?>"><span>Shared Tracks</span></a><?php endif; ?>
          <?php if (has_permission('listening.view')): ?><a class="<?= $adminActive === 'listening' ? 'active' : '' ?>" href="<?= e(url('/admin/listening.php')) ?>"><span>Listening Analytics</span></a><a class="<?= $adminActive === 'analytics' ? 'active' : '' ?>" href="<?= e(url('/admin/analytics.php')) ?>"><span>Music Analytics</span></a><?php endif; ?>
        </div>
      </section>
    </nav>

    <div class="admin-sidebar-bottom"><a href="<?= e(url('/index.php')) ?>">View Website</a></div>
  </aside>

  <main class="admin-content<?= $adminCanvasMode ? ' admin-content-canvas' : '' ?>">
    <header class="admin-page-header" data-admin-standard-header>
      <button class="admin-mobile-menu admin-header-menu" id="adminMenuToggle" type="button" aria-label="Open admin navigation" aria-expanded="false" aria-controls="adminSidebar">☰</button>
      <div class="admin-page-title"><span><?= e($siteBrandName) ?> Admin</span><h1 title="<?= e($adminTitle) ?>"><?= e($adminTitle) ?></h1></div>
      <div class="admin-page-actions">
        <?= vp3_phone_workspace_button_v1($user) ?>
        <div class="admin-user-menu" id="adminUserMenu">
          <button class="admin-user-menu-button" id="adminUserMenuButton" type="button" aria-label="User menu" aria-expanded="false" aria-controls="adminUserDropdown">
            <span class="admin-avatar admin-avatar-sm"><?php if (user_avatar_url($user) !== ''): ?><img src="<?= e(user_avatar_url($user)) ?>" alt=""><?php else: ?><span><?= e(user_initials($user)) ?></span><?php endif; ?></span>
            <span class="admin-user-menu-copy"><strong><?= e($user['display_name'] ?? '') ?></strong><small><?= e($adminRoleSummary) ?></small></span><span class="admin-user-chevron">⌄</span>
          </button>
          <div class="admin-user-dropdown" id="adminUserDropdown" hidden>
            <div class="admin-user-dropdown-head"><span class="admin-avatar admin-avatar-lg"><?php if (user_avatar_url($user) !== ''): ?><img src="<?= e(user_avatar_url($user)) ?>" alt=""><?php else: ?><span><?= e(user_initials($user)) ?></span><?php endif; ?></span><div><strong><?= e($user['display_name'] ?? '') ?></strong><span><?= e($user['email'] ?? '') ?></span></div></div>
            <nav class="admin-user-dropdown-links" aria-label="Admin user menu">
              <?php foreach(['account'=>'Account','admin'=>'Administration','session'=>''] as $group=>$groupLabel):
                $groupLinks=array_filter($adminUserMenuLinks,static fn($link)=>$link['group']===$group);if(!$groupLinks)continue; ?>
                <div class="admin-user-menu-group" role="group" aria-label="<?= e($groupLabel?:'Session') ?>">
                  <?php if($groupLabel): ?><span class="admin-user-menu-group-label"><?= e($groupLabel) ?></span><?php endif; ?>
                  <?php foreach($groupLinks as $menuLink): ?><?php if (($menuLink['group'] ?? '') === 'session' && function_exists('vp3_web_logout_form_v1')): ?><?= vp3_web_logout_form_v1((string)$menuLink['label'],'admin-user-logout') ?><?php else: ?><a<?= !empty($menuLink['danger'])?' class="admin-user-logout"':'' ?> href="<?= e($menuLink['url']) ?>"><span><?= e($menuLink['label']) ?></span></a><?php endif; ?><?php endforeach; ?>
                </div>
              <?php endforeach; ?>
            </nav>
          </div>
        </div>

        <div class="admin-notification-menu" id="adminNotificationMenu">
          <button class="admin-notification-button" id="adminNotificationButton" type="button" aria-expanded="false" aria-controls="adminNotificationDropdown" aria-label="Notifications"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg><?php if ($adminNotificationCount > 0): ?><span class="admin-notification-badge"><?= $adminNotificationCount > 99 ? '99+' : (int)$adminNotificationCount ?></span><?php endif; ?></button>
          <div class="admin-notification-dropdown" id="adminNotificationDropdown" hidden>
            <div class="admin-notification-head"><strong>Notifications</strong><?php if ($adminNotificationCount > 0): ?><span><?= (int)$adminNotificationCount ?> unread</span><?php endif; ?></div>
            <div class="admin-notification-list"><?php foreach ($adminNotifications as $notification): ?><a class="<?= !(int)$notification['is_read'] ? 'unread' : '' ?>" href="<?= e(url('/notifications.php?open=' . (int)$notification['id'])) ?>"><span class="admin-notification-dot"></span><span><strong><?= e($notification['title']) ?></strong><small><?= e($notification['body']) ?></small></span></a><?php endforeach; ?><?php if (!$adminNotifications): ?><div class="admin-notification-empty">No notifications yet.</div><?php endif; ?></div>
            <a class="admin-notification-all" href="<?= e(url('/notifications.php')) ?>">View all notifications →</a>
          </div>
        </div>
      </div>
    </header>

    <?php if ($notice): ?><div class="notice notice-auto-dismiss" data-auto-dismiss="2600" role="status"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($errorNotice): ?><div class="notice error"><?= e($errorNotice) ?></div><?php endif; ?>
