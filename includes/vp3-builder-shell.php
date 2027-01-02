<?php
declare(strict_types=1);

// Use the same authenticated navigation and header as the Music workspace.
$mainSidebarUser = $memberHeaderUser = current_user();
$mainSidebarActive = $memberHeaderActiveKey = 'vp3_builder';
$mainSidebarBuilderWorkspaceId = $ctx['workspaceId'];
$memberHeaderTitle = 'VP3 Builder';
$memberHeaderSubtitle = $ctx['title'];
$memberHeaderSection = 'Music';
// A fixed chat composer would cover the upload controls on small screens.
// Keep chat in the sidebar and leave the private media workspace to Builder.
$mainSidebarShowAgentOrb = $memberHeaderShowAgentOrb = false;
$memberHeaderShowTranscriptions = false;
// The editor's same-origin policy excludes provider signaling. The authorized
// call window owns its own media and connection policy.
$memberHeaderPhoneWindowOnly = true;
ob_start();
require __DIR__.'/main-sidebar.php';
$builderSidebar = ob_get_clean();
ob_start();
require __DIR__.'/member-header.php';
$builderHeader = ob_get_clean();

// Only the standard shell's JSON configuration assignments need inline script
// hashes. Never include the draft, title or editor HTML in the policy scan.
$scripts = [];
preg_match_all('~<script(?: data-chat-notification-drawer-config)?>([^<]+)</script>~',
    $builderSidebar.$builderHeader, $matches);
foreach ($matches[1] as $script) {
    if (preg_match('~\Awindow\.VP3_(NOTIFICATION_DRAWER|GITHUB_ADMIN_UPDATES_V1|CODING_CANVAS_V1)=(\{.*\});(?:window\.STONEFELLOW_\1=window\.VP3_\1;)?\z~s', $script, $config)
        && is_object(json_decode($config[2]))) {
        $scripts[] = $script;
    }
}
// The legacy sign-out form and optional admin update notice use static
// style attributes. Hash just those attributes on the member page. All API
// responses and the standalone claim path retain the default policy.
preg_match_all('~<(?:form action="[^"]*/logout\.php" method="post"|button type="submit" class="agent-menu-link logout"|(?:aside|p|button) [^<>]*data-github-(?:admin-update|update-text|update-dismiss)[^<>]*) style="([^"]+)"~',
    $builderSidebar.$builderHeader, $styles);
vp3b_private_headers($scripts, $styles[1], true);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#ffffff">
<meta name="robots" content="noindex,nofollow">
<title>VP3 Builder | Music</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>">
<script defer src="<?= e(url('/vp3-builder-navigation.js?v='.substr(hash_file('sha256',dirname(__DIR__).'/vp3-builder-navigation.js'),0,12))) ?>"></script>
<?= $builderAssets ?>
</head>
<body class="vp3-builder-page" data-config="<?= $e(vp3b_encode($client)) ?>">
<div class="chat-app">
    <?= $builderSidebar ?>
    <div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
    <main class="chat-main music-main">
        <?= $builderHeader ?>
        <div class="builder-scroll"><?= $builderContent ?></div>
    </main>
</div>
</body>
</html>
