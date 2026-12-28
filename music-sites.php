<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_login();
$user=current_user();$pdo=db();
if(!$pdo){http_response_code(503);exit('Database unavailable.');}
$requested=max(0,(int)($_GET['workspace']??0));
$workspace=music_workspace_resources_v330_resolve_active($pdo,$user,$requested);
if(!$workspace){http_response_code(403);exit('Choose a Music Workspace that you can access.');}
$workspaceId=(int)$workspace['id'];
$canManage=music_provider_v1_manager($pdo,$workspaceId,(int)$user['id'])!==null;
$ready=music_provider_v1_schema_ready($pdo);
$memberHeaderUser=$user;$memberHeaderTitle='Music sites';$memberHeaderSubtitle=(string)$workspace['workspace_name'];$memberHeaderActions='';
$configError='';
try{$providerUrl=music_provider_v1_base_url().'/api/music-provider-v1.php';}catch(MusicProviderV1Exception $error){$providerUrl='';$configError=$error->getMessage();}
$enabled=$canManage&&$ready&&$providerUrl!=='';
$scriptVersion=substr(hash_file('sha256',__DIR__.'/assets/js/music-provider-sites-v1.js'),0,12);
$styleVersion=substr(hash_file('sha256',__DIR__.'/assets/css/music-provider-sites-v1.css'),0,12);
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 | Sites &amp; streaming</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>"><link rel="stylesheet" href="<?= e(url('/assets/css/music-provider-sites-v1.css?v='.$styleVersion)) ?>"></head>
<body class="music-provider-page"><div class="chat-app"><?php $workspaceSidebarUser=$user;$workspaceSidebarActive='music_workspace';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?>
<div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div><main class="chat-main music-sites-main"><?php require __DIR__.'/includes/member-header.php'; ?>
<div class="music-sites-wrap" id="musicProviderSites" data-endpoint="<?= e(url('/api/music-provider-manage-v1.php')) ?>" data-workspace="<?= $workspaceId ?>" data-csrf="<?= e(csrf_token()) ?>" data-enabled="<?= $enabled?'true':'false' ?>">
<nav class="music-sites-breadcrumb" aria-label="Music navigation"><a href="<?= e(url('/music-workspace.php?workspace='.$workspaceId)) ?>">Music Workspace</a><span aria-hidden="true">/</span><span>Sites &amp; streaming</span></nav>
<header class="music-sites-hero"><div><p class="music-sites-kicker">Your music, on your sites</p><h1>Sites &amp; streaming</h1><p>Keep your audio in VP3. Choose the songs each artist site can stream, verify its address, and control its access here.</p></div><a class="music-sites-button" href="<?= e(url('/music-library.php?workspace='.$workspaceId)) ?>">Open song catalog</a></header>
<?php if(!$canManage): ?><div class="music-sites-notice" role="status">A workspace owner or manager can register sites and choose their songs.</div>
<?php elseif(!$ready): ?><div class="music-sites-notice" role="status">Install the Music Provider database upgrade to connect an artist site. Your existing music catalog is unchanged.</div>
<?php elseif($configError!==''): ?><div class="music-sites-notice" role="status"><?= e($configError) ?></div><?php endif; ?>
<?php if($enabled): ?>
<div id="musicProviderStatus" class="music-sites-status" role="status" aria-live="polite">Loading your sites…</div>
<button type="button" class="music-sites-button" id="musicProviderRetry" hidden>Retry last request</button>
<section class="music-sites-secret" id="musicProviderSecret" hidden aria-labelledby="musicProviderSecretTitle"><h2 id="musicProviderSecretTitle">Save this site credential</h2><p>Copy it into your artist site’s private server settings. It is shown only in this page session. Reconnect the site if you lose it.</p><label for="musicProviderCredential">Site backend credential</label><textarea id="musicProviderCredential" rows="3" readonly spellcheck="false" autocomplete="off"></textarea><div class="music-sites-actions"><button type="button" id="musicProviderCopyCredential" class="music-sites-button">Copy credential</button><button type="button" id="musicProviderHideCredential" class="music-sites-button">Hide credential</button></div></section>
<section class="music-sites-panel" aria-labelledby="musicProviderListTitle"><div class="music-sites-section-head"><div><p class="music-sites-kicker">Connections</p><h2 id="musicProviderListTitle">Registered sites</h2></div><button type="button" class="music-sites-button" id="musicProviderRefresh">Refresh sites</button></div><div id="musicProviderSiteList" class="music-sites-grid" aria-live="polite"></div></section>
<section class="music-sites-panel" aria-labelledby="musicProviderCreateTitle"><p class="music-sites-kicker">Add a connection</p><h2 id="musicProviderCreateTitle">Register an artist site</h2><p class="music-sites-muted">Register production and staging sites separately. Only published public songs that you explicitly select will be available.</p>
<form id="musicProviderCreate" class="music-sites-form"><label>Site name<input name="label" maxlength="120" required placeholder="My artist website" autocomplete="organization"></label><label>Site address<input name="origin" type="url" maxlength="261" required placeholder="https://music.example.com" autocomplete="url"><small>Use the HTTPS origin without a page path.</small></label><label>Environment<select name="environment"><option value="production">Production</option><option value="staging">Staging / testing</option></select></label><button class="music-sites-button primary" type="submit">Register site</button></form></section>
<section id="musicProviderDetail" class="music-sites-panel" hidden aria-labelledby="musicProviderDetailTitle"><div class="music-sites-section-head"><div><p class="music-sites-kicker" id="musicProviderDetailOrigin"></p><h2 id="musicProviderDetailTitle">Site settings</h2></div><button type="button" class="music-sites-button" id="musicProviderCloseDetail">Close settings</button></div>
<div id="musicProviderVerification" class="music-sites-verification" hidden><h3>Verify this site</h3><p>Add the following verification response to your site’s connection endpoint, then verify the address. Stoneward’s import setup will automate this step when its client is installed.</p><p><strong>Endpoint</strong><br><code id="musicProviderVerificationUrl"></code></p><pre id="musicProviderVerificationJson"></pre><button type="button" class="music-sites-button primary" id="musicProviderVerify">Verify site</button></div>
<section class="music-sites-card" aria-labelledby="musicProviderPublishingTitle">
<h3 id="musicProviderPublishingTitle">Publish from Stoneward to VP3</h3>
<div role="status" aria-live="polite"><span class="music-sites-badge" id="musicProviderPublishingStatus">Checking access…</span>
<p id="musicProviderPublishingInfo"></p></div>
<button type="button" class="music-sites-button" id="musicProviderPublishingToggle" hidden></button>
</section>
<div class="music-sites-selection-head"><h3>Selected songs</h3><p class="music-sites-muted">Selection is a snapshot. New album tracks need a new selection. Saving a changed selection stops existing streams for this site; visitors can start a new session with the updated songs.</p><p id="musicProviderSelectedCount"></p></div>
<form id="musicProviderSearch" class="music-sites-search"><label for="musicProviderSearchText">Find published songs</label><div><input id="musicProviderSearchText" name="search" type="search" maxlength="100" placeholder="Search song titles"><button class="music-sites-button" type="submit">Search</button></div></form>
<div class="music-sites-actions"><button type="button" class="music-sites-button" id="musicProviderSelectDisplayed">Select displayed songs</button><button type="button" class="music-sites-button" id="musicProviderClearDisplayed">Clear displayed songs</button><button type="button" class="music-sites-button" id="musicProviderClearAll">Clear entire selection</button></div>
<div id="musicProviderUnavailable" hidden><h3>Selected songs that need attention</h3><p class="music-sites-muted">These selections are unavailable to visitors. Uncheck them to remove their site references, or restore their public availability in the Music Library.</p><div id="musicProviderUnavailableList" class="music-sites-catalog"></div></div>
<div id="musicProviderCatalog" class="music-sites-catalog"></div><button type="button" class="music-sites-button" id="musicProviderLoadMore" hidden>Load more songs</button>
<div class="music-sites-save"><button type="button" class="music-sites-button primary" id="musicProviderSaveSelection">Save song selection</button><span class="music-sites-muted">Private and unpublished songs stay unavailable to visitors.</span></div>
<details class="music-sites-advanced"><summary>Connection settings</summary><p>Reconnecting or changing the address stops current access and requires a fresh site verification. Selected song references are preserved.</p><div class="music-sites-actions"><button type="button" class="music-sites-button" id="musicProviderRotate">Reconnect with a new credential</button><button type="button" class="music-sites-button danger" id="musicProviderRevoke">Revoke site access</button></div><form id="musicProviderOriginForm" class="music-sites-search"><label for="musicProviderNewOrigin">Move to a new site address</label><div><input type="url" id="musicProviderNewOrigin" name="origin" required placeholder="https://new.example.com"><button type="submit" class="music-sites-button">Change address</button></div></form></details>
</section>
<?php endif; ?>
<div class="music-sites-actions">
<?php if((int)($workspace['artist_user_id']??0)===(int)$user['id']): ?><a class="music-sites-button" href="<?=e(url('/music-connected-artist.php?workspace='.$workspaceId))?>">Review artist details</a><?php endif; ?>
<a class="music-sites-button" href="<?=e(url('/vp3-edition.html'))?>" target="_blank" rel="noopener noreferrer">Offline edition studio ↗</a></div>
<section class="music-sites-note"><h2>What this connection supports</h2><p>Approved sites can browse their selected catalog and stream public recordings with source-page attribution. Listening evidence and delivery usage are recorded separately. Artist analytics and earnings will use their own reporting and payment setup.</p><details><summary>API connection details</summary><p>Keep the management credential on your site’s server. Visitors receive access for one playback session and do not need a VP3 account.</p><?php if($providerUrl): ?><p><strong>Provider API</strong><br><code><?= e($providerUrl) ?></code></p><?php endif; ?><p>Media tickets last five minutes and can be renewed within the same playback session. Private or paid listening, music downloads, and automatic royalty payments are not enabled by this connection.</p></details></section>
</div></main></div><?php if($enabled): ?><script src="<?= e(url('/assets/js/music-provider-sites-v1.js?v='.$scriptVersion)) ?>" defer></script><?php endif; ?></body></html>
