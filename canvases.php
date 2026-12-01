<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/coding-canvas-jobs-v1.php';
require_once __DIR__.'/includes/hardware-builds-config-v1.php';

require_login();
require_permission('account.access');
require_permission('chat.access');
header('Cache-Control: private, no-store');

$pdo = db();
$user = current_user();
if (!$pdo || !$user) {
    http_response_code(503);
    exit('Canvases are unavailable right now.');
}

$agents = $canvases = [];
$agentId = 0;
$agent = null;
$error = '';
try {
    $agents = user_agent_system_schema_ready_v236($pdo) ? user_agents_list_v236($pdo,(int)$user['id'],true) : [];
    $selection = $_GET['agent'] ?? '';
    if ($selection === '') {
        $agentId = (int)($agents[0]['id'] ?? 0);
    } elseif (!is_string($selection)) {
        throw new InvalidArgumentException('Choose an available Agent.');
    } elseif (strcasecmp($selection,'system') !== 0) {
        $agentId = filter_var($selection,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($agentId === false) throw new InvalidArgumentException('Choose an available Agent.');
    }
    $live = vp3_coding_canvas_scope_v1($pdo,$user,$agentId,0);
    $agent = vp3_agent_chat_resolve_agent_v380($pdo,$live,$agentId);
    $canvases = vp3_coding_canvas_list_v1($pdo,$live,$agentId);
} catch (InvalidArgumentException) {
    http_response_code(400);
    $error = 'Choose an available Agent to open its canvases.';
} catch (RuntimeException $exception) {
    $status = $exception instanceof PDOException ? 503 : (int)$exception->getCode();
    if (!in_array($status,[403,404,503],true)) $status = 503;
    http_response_code($status);
    $error = $status === 503 ? 'Canvases are unavailable right now.' : 'You can’t open canvases for this Agent.';
}

$agentKey = $agentId ?: 'system';
$canBuild = $error === '' && personal_capability_has_v242('personal_knowledge.manage',$live);
$originAccess = [];
$chatUrl = static fn(array $params = []): string => url('/chat.php?'.http_build_query(['agent'=>$agentKey] + $params,'','&',PHP_QUERY_RFC3986));
$artwork = static fn(mixed $value): string => is_string($value) && str_starts_with($value,'/')
    && !str_starts_with($value,'//') && !str_contains($value,'\\') && !preg_match('/[\x00-\x20\x7f]/',$value) ? $value : '';
$vp3CanvasPageAgentId = $error === '' ? $agentId : null;
$catalogVersion = substr(hash_file('sha256',__DIR__.'/coding-canvas-catalog-v1.js'),0,12);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= e(system_agent_name()) ?> | Canvases</title>
  <link rel="stylesheet" href="<?= e(url('/chat.css?v='.substr(hash_file('sha256',__DIR__.'/chat.css'),0,12))) ?>">
  <link rel="stylesheet" href="<?= e(url('/coding-canvas-catalog-v1.css?v='.substr(hash_file('sha256',__DIR__.'/coding-canvas-catalog-v1.css'),0,12))) ?>">
  <script src="<?= e(url('/coding-canvas-catalog-v1.js?v='.$catalogVersion)) ?>" defer></script>
</head>
<body class="vp3-canvas-catalog-page">
<div class="chat-app">
  <?php $workspaceSidebarUser=$user;$workspaceSidebarActive='canvases';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?>
  <div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
  <main class="chat-main vp3-canvas-library-main">
    <?php $memberHeaderUser=$user;$memberHeaderActiveKey='canvases';require __DIR__.'/includes/member-header.php'; ?>
    <section class="vp3-canvas-library" data-canvas-catalog data-owner="<?= (int)$user['id'] ?>" data-agent="<?= (int)$agentId ?>" data-new-url="<?= e($chatUrl(['canvas_new'=>1])) ?>" aria-labelledby="canvasCatalogTitle">
      <header class="vp3-canvas-library-toolbar">
        <div><p class="vp3-canvas-library-eyebrow">YOUR WORKSPACE</p><h1 id="canvasCatalogTitle">My canvases</h1><p class="vp3-canvas-library-subtitle">Your apps, tools and works in progress.</p></div>
        <div class="vp3-canvas-library-tools">
          <?php if ($agents): ?>
            <form method="get" action="<?= e(url('/canvases.php')) ?>">
              <label for="canvasLibraryAgent">Agent</label>
              <select name="agent" id="canvasLibraryAgent">
                <option value="system"<?= $agentKey === 'system' ? ' selected' : '' ?>><?= e(system_agent_name()) ?></option>
                <?php foreach ($agents as $option): ?><option value="<?= (int)$option['id'] ?>"<?= $agentKey === (int)$option['id'] ? ' selected' : '' ?>><?= e($option['display_name']) ?></option><?php endforeach; ?>
              </select>
              <button class="vp3-canvas-library-action" type="submit">Show canvases</button>
            </form>
          <?php endif; ?>
          <?php if ($canBuild): ?><a class="vp3-canvas-library-action primary" href="<?= e($chatUrl(['canvas_new'=>1])) ?>">+ New canvas</a><?php endif; ?>
        </div>
      </header>
      <?php if ($error !== ''): ?>
        <p class="vp3-canvas-library-empty" role="status"><?= e($error) ?></p>
      <?php else: ?>
        <div class="vp3-canvas-library-filterbar" data-catalog-tools hidden>
          <label class="vp3-canvas-library-search"><span class="vp3-canvas-library-sr">Search canvases</span><input type="search" data-catalog-search placeholder="Search canvases…" maxlength="120"></label>
          <div class="vp3-canvas-library-filters" role="group" aria-label="Filter canvases">
            <?php foreach (['all'=>'All','favorites'=>'Favorites','active'=>'Active','drafts'=>'Drafts','hidden'=>'Hidden'] as $key=>$label): ?><button type="button" data-catalog-filter="<?= $key ?>" aria-pressed="<?= $key==='all'?'true':'false' ?>"><?= $label ?></button><?php endforeach; ?>
          </div>
          <div class="vp3-canvas-library-layout" role="group" aria-label="Catalog layout"><button type="button" data-catalog-layout="grid" aria-pressed="true">Grid</button><button type="button" data-catalog-layout="list" aria-pressed="false">List</button></div>
        </div>
        <p class="vp3-canvas-library-results" data-catalog-status role="status" aria-live="polite"></p>
        <ul class="vp3-canvas-library-list" aria-label="Saved canvases" data-catalog-list>
          <?php foreach ($canvases as $canvas):
              $id=$canvas['id'];$title=trim($canvas['title'])?:'Untitled canvas';$active=$canvas['active_revision'];$draft=$canvas['draft_revision'];$conversation=$canvas['conversation_id'];
              $originAccess[$conversation]??=$conversation>0&&vp3_agent_chat_conversation_v380($pdo,$conversation,(int)$live['id'],$agent)!==null;
              $openParams=['canvas_id'=>$id];if($originAccess[$conversation])$openParams['conversation_id']=$conversation;
              $icon=$artwork($canvas['icon_url']??null);$thumbnail=$artwork($canvas['thumbnail_url']??null);$editRevision=$draft??$active;
              $hidden=$canvas['hidden']===true;
          ?>
            <li class="vp3-canvas-library-item" data-catalog-card data-id="<?= e($id) ?>" data-title="<?= e($title) ?>" data-active="<?= $active!==null?'1':'0' ?>" data-draft="<?= $draft!==null&&$draft!==$active?'1':'0' ?>" data-hidden="<?= $hidden?'1':'0' ?>">
              <div class="vp3-canvas-library-art">
                <?php if($thumbnail!==''): ?><img src="<?= e($thumbnail) ?>" alt="" class="vp3-canvas-library-thumb" loading="lazy" width="480" height="270">
                <?php else: ?><div class="vp3-canvas-library-thumb fallback" aria-hidden="true"><span><?= e(mb_strtoupper(mb_substr($title,0,1))) ?></span><small>Canvas app</small></div><?php endif; ?>
              </div>
              <div class="vp3-canvas-library-item-content">
                <div class="vp3-canvas-library-item-heading">
                  <?php if($icon!==''): ?><img src="<?= e($icon) ?>" alt="" class="vp3-canvas-library-icon" loading="lazy" width="32" height="32"><?php else: ?><span class="vp3-canvas-library-icon fallback" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($title,0,1))) ?></span><?php endif; ?>
                  <h2><?= e($title) ?></h2><button type="button" class="vp3-canvas-library-favorite" data-catalog-favorite aria-label="<?= e('Favorite '.$title) ?>" aria-pressed="false" hidden>☆</button>
                </div>
                <div class="vp3-canvas-library-status">
                  <?php if($active!==null): ?><span class="vp3-canvas-library-badge active">Active v<?= (int)$active ?></span><?php endif; ?>
                  <?php if($draft!==null&&$draft!==$active): ?><span class="vp3-canvas-library-badge draft">Draft v<?= (int)$draft ?></span><?php endif; ?>
                  <?php if($hidden): ?><span class="vp3-canvas-library-badge">Hidden from shortcuts</span><?php endif; ?>
                  <?php if($active===null&&$draft===null): ?><span>Preview unavailable</span><?php endif; ?>
                </div>
                <div class="vp3-canvas-library-actions">
                  <?php if($active!==null): ?><a class="vp3-canvas-library-action primary" href="<?= e($chatUrl($openParams+['canvas_revision'=>$active])) ?>" aria-label="<?= e('Open app '.$title) ?>">Open app</a><?php endif; ?>
                  <?php if($editRevision!==null): ?><a class="vp3-canvas-library-action<?= $active===null?' primary':'' ?>" href="<?= e($chatUrl($openParams+['canvas_revision'=>$editRevision,'canvas_edit'=>1])) ?>" aria-label="<?= e('Edit '.$title) ?>"><?= $draft!==null&&$draft!==$active?'Edit draft':'Edit app' ?></a><?php endif; ?>
                </div>
              </div>
            </li>
          <?php endforeach; ?>
          <?php if(vp3_hardware_builds_enabled_v1()): ?>
            <li class="vp3-canvas-library-item builtin" data-catalog-card data-title="Hardware Builds" data-active="0" data-draft="0" data-hidden="0">
              <div class="vp3-canvas-library-art"><div class="vp3-canvas-library-thumb hardware" aria-hidden="true"><span>◈</span><small>Boards · batteries · connections</small></div></div>
              <div class="vp3-canvas-library-item-content"><div class="vp3-canvas-library-item-heading"><span class="vp3-canvas-library-icon fallback" aria-hidden="true">◈</span><h2>Hardware Builds</h2></div><div class="vp3-canvas-library-status"><span class="vp3-canvas-library-badge">Built-in workspace</span></div><p class="vp3-canvas-library-subtitle">3D kits, component requirements and SDK tracking.</p><div class="vp3-canvas-library-actions"><a class="vp3-canvas-library-action primary" href="<?= e($chatUrl(['hardware_builds'=>1])) ?>">Open Hardware Builds</a></div></div>
            </li>
          <?php endif; ?>
        </ul>
        <div class="vp3-canvas-library-empty" data-catalog-empty<?= $canvases||vp3_hardware_builds_enabled_v1()?' hidden':'' ?>><h2>No canvases yet</h2><p>Create an app with your Agent using the shared chat footer.</p><?php if($canBuild): ?><a class="vp3-canvas-library-action primary" href="<?= e($chatUrl(['canvas_new'=>1])) ?>">Create your first canvas</a><?php endif; ?></div>
      <?php endif; ?>
    </section>
  </main>
</div>
</body>
</html>
