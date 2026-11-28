<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/music-catalog-review-v1.php';
require_once __DIR__.'/includes/music-catalog-review-destination-v1.php';
require_login();
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$user=current_user();$pdo=db();
try{
    if(!in_array((string)($_SERVER['REQUEST_METHOD']??'GET'),['GET','HEAD'],true))throw new RuntimeException('Use a catalog review link.',405);
    $destination=vp3_music_catalog_review_destination_parse_v1((string)($_SERVER['QUERY_STRING']??''));
    if(!$pdo||!vp3_music_catalog_review_ready_v1($pdo))throw new RuntimeException('Catalog review needs the database upgrade.',503);
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,(int)$destination['workspace_id']);
    $workspaceId=(int)$scope['workspace']['id'];
    $workspaceName=(string)$scope['workspace']['name'];
    $workspaces=array_values(array_filter(music_workspace_resources_v330_accessible_workspaces($pdo,$user),
        static fn(array $item):bool=>music_workspace_resources_v330_can_manage($pdo,(int)$item['id'],'tracks',$user)));
}catch(Throwable $error){
    $status=in_array((int)$error->getCode(),[403,404,405,422,503],true)?(int)$error->getCode():503;
    http_response_code($status);
    if($status===405)header('Allow: GET, HEAD');
    $message=match($status){
        403,404=>'This catalog review is unavailable to your current account. Open a Music Workspace you can manage.',
        422=>'This catalog review link is invalid. Open the original workspace and try again.',
        405=>'Open catalog review using its page link.',
        default=>'Catalog review is temporarily unavailable. Check that the Music database upgrade is complete, then try again.',
    };
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Catalog review unavailable</title></head><body><main><h1>Catalog review unavailable</h1><p><?= e($message) ?></p><a href="<?= e(url('/music-workspace.php')) ?>">Open Music Workspace</a></main></body></html><?php
    exit;
}
$memberHeaderUser=$user;$memberHeaderTitle='Catalog review';$memberHeaderSubtitle=$workspaceName;$memberHeaderActions='';
$scriptVersion=substr(hash_file('sha256',__DIR__.'/assets/js/music-catalog-review-v1.js'),0,12);
$styleVersion=substr(hash_file('sha256',__DIR__.'/assets/css/music-catalog-review-v1.css'),0,12);
$jsonFlags=JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE;
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#f7f8fa"><title>VP3 | Catalog review</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>"><link rel="stylesheet" href="<?= e(url('/assets/css/music-catalog-review-v1.css?v='.$styleVersion)) ?>"></head>
<body><div class="chat-app"><?php $workspaceSidebarUser=$user;$workspaceSidebarActive='music_workspace';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?>
<div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div><main class="chat-main mcr-main"><?php require __DIR__.'/includes/member-header.php'; ?>
<div class="mcr-scroll"><nav class="mcr-navigation" aria-label="Catalog review navigation">
<?php if(count($workspaces)>1): ?><form method="get" action="<?= e(url('/music-catalog-review.php')) ?>"><label>Workspace <select name="workspace" onchange="this.form.submit()"><?php foreach($workspaces as $item): ?><option value="<?= (int)$item['id'] ?>" <?= (int)$item['id']===$workspaceId?'selected':'' ?>><?= e((string)$item['workspace_name']) ?></option><?php endforeach; ?></select></label><noscript><button type="submit">Open workspace</button></noscript></form><?php else: ?><span><?= e($workspaceName) ?></span><?php endif; ?>
<a href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab=tracks')) ?>">Back to Music Library</a></nav>
<section id="musicCatalogReview" class="mcr-review" data-catalog-review
    data-owner="<?= (int)$user['id'] ?>" data-workspace="<?= $workspaceId ?>" data-workspace-name="<?= e($workspaceName) ?>"
    data-csrf="<?= e(csrf_token()) ?>" data-endpoint="<?= e(url('/api/music-catalog-review-v1.php')) ?>"
    data-review-url="<?= e(url('/music-catalog-review.php')) ?>"
    data-filters="<?= e(json_encode($destination['filters'],$jsonFlags)) ?>"
    data-preview="<?= e(json_encode($destination['preview'],$jsonFlags)) ?>">
    <h1>Catalog review</h1><p role="status">Opening the current workspace catalog…</p>
    <noscript>Enable JavaScript to search the catalog and review contributor changes. Individual song details remain available in Music Library.</noscript>
</section></div></main></div>
<script src="<?= e(url('/assets/js/music-catalog-review-v1.js?v='.$scriptVersion)) ?>" defer></script>
</body></html>
