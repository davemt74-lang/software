<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/music-connected-artist.php';
require_login();
$user=current_user();$pdo=db();$workspace=(int)($_GET['workspace']??0);
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
if(!$pdo||!music_connect_ready($pdo)){http_response_code(503);exit('Run Database Upgrade for VP3 Connect.');}
$owner=$pdo->prepare('SELECT workspace_name FROM artist_workspaces_v181 WHERE id=? AND artist_user_id=?');
$owner->execute([$workspace,$user['id']]);$name=$owner->fetchColumn();
if(!$name||!music_provider_v1_manager($pdo,$workspace,(int)$user['id'])){http_response_code(403);exit('Only the artist owner can approve these fields.');}
$message='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!verify_csrf()||!in_array($_POST['decision']??'',['approve','remove'],true)){http_response_code(403);exit('Refresh this review.');}
    try{
        music_connected_artist_review($pdo,(int)$user['id'],$workspace,(string)($_POST['site']??''),(int)($_POST['version']??0),$_POST['decision']==='approve');
        redirect(url('/music-connected-artist.php?workspace='.$workspace));
    }catch(MusicProviderV1Exception $error){$message=$error->getMessage();}
}
$sites=$pdo->prepare("SELECT s.* FROM music_provider_sites_v1 s INNER JOIN music_provider_artist_v1 a ON a.site_id=s.site_id AND a.site_revision=s.revision
 WHERE s.workspace_id=? AND s.status='active' ORDER BY a.updated_at DESC");
$sites->execute([$workspace]);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>VP3 | Artist details</title>
<link rel="stylesheet" href="<?=e(url('/assets/css/music-provider-sites-v1.css'))?>"></head>
<body class="music-provider-page"><main class="music-sites-wrap">
<a class="music-sites-button" href="<?=e(url('/music-sites.php?workspace='.$workspace))?>">← Sites &amp; streaming</a>
<header class="music-sites-hero"><div><p class="music-sites-kicker"><?=e($name)?></p><h1>Artist details</h1>
<p>Review what Stoneward can add to your public About section. The latest approved site supplies these details. Only approved agent notes go to your profile agent. Your account details and privacy stay the same.</p></div></header>
<?php if($message): ?><p role="alert"><?=e($message)?></p><?php endif; ?>
<?php $shown=0;foreach($sites->fetchAll(PDO::FETCH_ASSOC) as $site):
$review=music_connected_artist_read($pdo,$site);if(!$review['active'])continue;$shown++; ?>
<section class="music-sites-panel">
<p class="music-sites-kicker"><?= $review['approved']?'Approved':'Ready to review' ?> · Revision <?= $review['version'] ?></p>
<h2><?=e($site['origin'])?></h2>
<?php foreach($review['snapshot'] as $field=>$value): ?>
<h3><?=e(MUSIC_ARTIST_FIELDS[$field])?></h3>
<?php if($field==='photo'): ?><a target="_blank" rel="noopener noreferrer" href="<?=e($value)?>">Review portrait on the artist site ↗</a>
<?php else: ?><p><?=e($value)?></p><?php endif;endforeach; ?>
<form method="post"><?=csrf_field()?><input name="site" type="hidden" value="<?=e($site['site_id'])?>">
<input name="version" type="hidden" value="<?= $review['version']?>">
<?php if(!$review['approved']): ?><button name="decision" value="approve" class="music-sites-button primary">Approve selected fields</button>
<?php else: ?><button name="decision" value="remove" class="music-sites-button danger">Stop sharing</button><?php endif; ?>
</form></section>
<?php endforeach;if(!$shown): ?><p>Nothing to review yet. Select public fields in Stoneward Settings → VP3 Connect → Artist details.</p><?php endif; ?>
</main></body></html>
