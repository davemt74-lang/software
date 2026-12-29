<?php
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$brand = $ctx['brand']==='vp3' ? 'VP3 Music' : 'Stoneward Admin';
$client = array_intersect_key($ctx,array_flip(['title','endpoint','csrf','releaseTitle']));
$client['snapshots'] = isset($ctx['snapshots']);
$client['identity'] = vp3b_hash([$ctx['brand'],$ctx['scope'],$ctx['actor'] ?? '']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>VP3 Builder · <?= $brand ?></title>
<link rel="stylesheet" href="/assets/vp3-builder/builder.css">
<?php if (vp3d_enabled() && $ctx['publish']): ?>
<link rel="stylesheet" href="/assets/vp3-builder/dispatch.css">
<link rel="stylesheet" href="/assets/vp3-builder/production.css">
<script defer src="/assets/vendor/qrcode-generator-2.0.4.js"></script>
<script defer src="/assets/vp3-builder/production.js"></script>
<script defer src="/assets/vp3-builder/dispatch.js"></script>
<?php endif ?>
<script defer src="/assets/vp3-builder/builder.js"></script>
</head>
<body data-config="<?= $e(vp3b_encode($client)) ?>">
<header><div class="wrap row">
<a class="back" href="<?= $e($ctx['back']) ?>">‹ &nbsp;<?= $brand ?></a>
<strong class="logo"><i aria-hidden="true"></i> VP3 Builder</strong>
<div class="actions row"><button id="home" hidden>Drafts</button><button id="save" class="primary" hidden>Save draft</button></div>
</div></header>
<main class="wrap">
<div id="notice" role="status" aria-live="polite">Opening private workspace…</div>
<div id="conflict" hidden><button id="fork">Save as a copy</button> <button id="reload">Reopen saved draft</button></div>
<section id="dashboard" hidden>
<div class="overline">Private studio</div><h1>Make an edition.</h1>
<p>Start with a master recording or bring in a release from your library.</p>
<div id="kinds">
<?php foreach (['single'=>['Single','One song'],'ep'=>['EP','Short release'],'album'=>['Album','Full sequence']] as $kind=>[$title,$description]): ?>
<button class="kind <?= $kind ?>" data-new="<?= $kind ?>">
<span class="sleeve" aria-hidden="true"><i></i></span>
<span><b>New <?= $kind==='ep'?'EP':$kind ?></b><small><?= $description ?></small></span>
<span class="arrow" aria-hidden="true"></span></button>
<?php endforeach ?>
</div>
<div class="row"><h2>Recent drafts</h2><small id="count"></small></div>
<div id="recent"></div>
</section>
<section id="editor" hidden>
<div class="row"><div class="overline" id="revision"></div><small>Private test · Sales off</small></div>
<div class="intro">
<label>Release title<input id="title" placeholder="Untitled release" maxlength="512"></label>
<label>Artist<input id="artist" maxlength="512"></label>
<label>Format<select id="kind"><option value="single">Single</option><option value="ep">EP</option><option value="album">Album</option></select></label>
</div>
<div class="layout">
<div>
<nav aria-label="Edition sections" id="sections">
<?php foreach ([0=>'Tracks',1=>'Photos',2=>'Liner notes',5=>'Extras',3=>'Sources',4=>'Review'] as $n=>$section): ?>
<button data-section="<?= $n ?>"><?= $section ?></button>
<?php endforeach ?>
</nav>
<div id="panel"></div>
<details id="vp3-cue-trial"><summary>Private cue trial</summary></details>
</div>
<aside>
<div class="row"><b>Listener preview</b><select id="mode" aria-label="Preview as"><option>Offline</option><option>Buyer</option><option>Guest</option></select></div>
<div id="preview"></div>
<audio id="player" controls controlslist="nodownload" preload="none" hidden></audio>
<div id="queue"></div>
</aside>
</div>
</section>
<section hidden id="desk"></section>
<footer>Private test editions only. Your public catalog stays unchanged.</footer>
</main>
<dialog id="library"><div class="row"><h2>Choose masters</h2><button id="close">Close</button></div>
<p>Only eligible local originals can enter this draft. Linked streams are references.</p>
<div id="choices"></div><button id="attach" class="primary">Import selected</button></dialog>
</body></html>
