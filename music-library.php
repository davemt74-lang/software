<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/music-song-metadata-form-v1.php';
require_login();
$user=current_user();$pdo=db();
if(!$pdo){http_response_code(503);exit('Database unavailable.');}
if(!music_workspace_resources_v330_schema_ready($pdo)||!artist_music_v185_schema_ready()||!artist_media_v182_schema_ready()){
    http_response_code(503);
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Music Library upgrade required</title></head><body><main><h1>Music Library needs a database upgrade</h1><p>An administrator must complete the VP3 database upgrade before this library can be used.</p><a href="<?= e(url('/upgrade.php')) ?>">Open database upgrade</a></main></body></html><?php
    exit;
}
$isPost=($_SERVER['REQUEST_METHOD']??'GET')==='POST';
$reviewInput=$isPost?$_POST:$_GET;
$reviewNavigation=(!$isPost&&array_key_exists('review',$reviewInput))||array_key_exists('review_return',$reviewInput)||array_key_exists('review_field',$reviewInput);
if($reviewNavigation){
    $exactWorkspace=$isPost?($reviewInput['workspace_id']??null):($reviewInput['workspace']??null);
    $exact=is_string($exactWorkspace)&&preg_match('/^[1-9][0-9]{0,9}$/D',$exactWorkspace)&&(float)$exactWorkspace<=2147483647;
    if(!$isPost){
        $workspaceKeys=[];
        foreach(explode('&',(string)($_SERVER['QUERY_STRING']??'')) as $part){
            $key=urldecode(explode('=',$part,2)[0]);
            if($key==='workspace'||str_starts_with($key,'workspace['))$workspaceKeys[]=$key;
        }
        $exact=$exact&&$workspaceKeys===['workspace'];
    }
    if(!$exact){http_response_code(422);exit('Choose one exact Music Workspace for catalog review.');}
}
$requested=max(0,(int)($isPost?($_POST['workspace_id']??0):($_GET['workspace']??0)));
$workspace=music_workspace_resources_v330_resolve_active($pdo,$user,$requested);
if(!$workspace){http_response_code(403);exit('No accessible Music Workspace was found.');}
$workspaceId=(int)$workspace['id'];
$role=music_workspace_resources_v330_member_role($pdo,$workspaceId,(int)$user['id']);
$canTracks=music_workspace_resources_v330_can_manage($pdo,$workspaceId,'tracks',$user);
$canAlbums=music_workspace_resources_v330_can_manage($pdo,$workspaceId,'albums',$user);
$canMedia=music_workspace_resources_v330_can_manage($pdo,$workspaceId,'media',$user);
$canProduction=music_workspace_resources_v330_can_manage($pdo,$workspaceId,'production',$user)||$canTracks;
$reviewMode=!$isPost&&($_GET['review']??null)==='1'&&empty($_GET['edit']);
if($reviewMode&&!$canTracks){http_response_code(403);exit('Your workspace role cannot review this catalog.');}
$reviewContext=music_song_review_context_v1($isPost?$_POST:$_GET);
$reviewFocus=music_song_review_focus_v1(($isPost?$_POST:$_GET)['review_field']??'');
$reviewFilters=music_song_review_context_v1(['review_return'=>'1','review_q'=>$_GET['q']??'',
    'review_issue'=>$_GET['issue']??'all','review_state'=>$_GET['state']??'active','review_after'=>$_GET['after']??'0']);
if($reviewMode&&!$reviewFilters){http_response_code(422);exit('The catalog review filters are invalid. Open Review catalog again.');}
$tab=($isPost?($_POST['kind']??'track'):($_GET['tab']??'tracks'));
$tab=in_array($tab,['album','albums'],true)?'albums':'tracks';
if($reviewMode)$tab='tracks';
if($role==='producer')$tab='tracks';
$archived=!$reviewMode&&$canTracks&&$tab==='tracks'&&((string)($_GET['archived']??$_POST['view_archived']??'')==='1');
$error='';$submitted=null;
if($isPost){
    $submitted=$_POST;
    $kind=$tab==='albums'?'album':'track';
    $action=music_song_metadata_form_text_v1($_POST['action']??'save');
    try{
        if(!verify_csrf())throw new RuntimeException('Your session expired. Your fields are kept below; reload your account session before retrying.');
        if($requested<1)throw new RuntimeException('Choose a Music Workspace before saving.');
        if(($kind==='track'&&!$canTracks)||($kind==='album'&&!$canAlbums))throw new RuntimeException('Your workspace role cannot change this catalog item.');
        $savedId=music_catalog_write($pdo,$workspaceId,$user,$kind,$action,$_POST,$_FILES);
        if($kind==='track'&&$action==='save'&&($_POST['after_save']??'')==='reaper')redirect(url('/music-project-import.php?workspace='.$workspaceId.'&track='.$savedId));
        flash('notice',$action==='delete'?($kind==='track'?'Song archived; its identity and history are preserved.':'Album removed; its tracks remain available.'):($action==='restore'?'Song restored as an unpublished draft.':'Music item saved.'));
        $destination='/music-library.php?workspace='.$workspaceId.'&tab='.$tab;
        if($action==='delete'&&$reviewContext)redirect(music_song_review_url_v1($workspaceId,$reviewContext));
        if($action!=='delete'){
            $destination.='&edit='.$savedId;
            if($reviewContext)$destination.='&'.http_build_query(music_song_review_params_v1($reviewContext,$reviewFocus),'','&',PHP_QUERY_RFC3986);
            $destination.='#editor';
        }
        redirect(url($destination));
    }catch(Throwable $e){
        if($e instanceof PDOException||$e instanceof Error){error_log('Music Library save failed: '.get_class($e).': '.$e->getMessage());$error='The song could not be saved. Your changes are kept below; try again after the service recovers.';}
        else $error=$e->getMessage();
    }
}
$workspaces=music_workspace_resources_v330_accessible_workspaces($pdo,$user);
$editId=max(0,(int)($submitted['id']??$_GET['edit']??0));
$reviewEditor=$reviewContext&&$editId>0;
$photos=!$reviewMode&&($canTracks||$canAlbums)?artist_media_v182_picker($pdo,$workspaceId,250):[];
$albums=$reviewMode?[]:artist_music_v185_albums($pdo,$workspaceId,true);
$tracks=$reviewMode||$reviewEditor?[]:artist_music_v185_tracks($pdo,$workspaceId,true,$archived);
if($archived)$tracks=array_values(array_filter($tracks,static fn(array $track):bool=>!empty($track['archived'])));
if($role==='producer'){
    $uid=(int)$user['id'];
    $tracks=array_values(array_filter($tracks,static function(array $track)use($pdo,$uid,$workspaceId):bool{
        $sourceId=(int)($track['source_track_id']??0);if($sourceId<1)return false;
        $s=$pdo->prepare('SELECT 1 FROM tracks WHERE id=? AND workspace_id=? AND producer_user_id=? LIMIT 1');$s->execute([$sourceId,$workspaceId,$uid]);return (bool)$s->fetchColumn();
    }));
}
$editing=$editId>0?($tab==='albums'?artist_music_v185_album($pdo,$workspaceId,$editId):artist_music_v185_track($pdo,$workspaceId,$editId)):null;
if($editId>0&&!$editing&&$error==='')$error='This item is unavailable in the selected workspace.';
$canEdit=$tab==='tracks'?$canTracks:$canAlbums;
$showForm=$canEdit&&($editing!==null||($editId===0&&(isset($_GET['new'])||$submitted!==null)));
$values=$submitted??$editing??[];
$metadataState=$showForm&&$tab==='tracks'?music_song_metadata_form_state_v1($pdo,$workspaceId,$editId,$user,$editing??[],$submitted):null;
$revision=$submitted!==null?music_song_metadata_form_text_v1($submitted['revision']??''):($editing?music_catalog_revision($editing):'');
$notice=flash('notice');
$memberHeaderUser=$user;$memberHeaderTitle='Music Library';$memberHeaderSubtitle=(string)$workspace['workspace_name'].' · '.ucfirst($role?:'member');$memberHeaderActions='';
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 | Music Library</title><link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>"><link rel="stylesheet" href="<?= e(url('/assets/css/music-song-metadata-form-v1.css?v='.(int)filemtime(__DIR__.'/assets/css/music-song-metadata-form-v1.css'))) ?>"><?php if($reviewMode): ?><link rel="stylesheet" href="<?= e(url('/assets/css/music-catalog-review-v1.css?v='.(int)filemtime(__DIR__.'/assets/css/music-catalog-review-v1.css'))) ?>"><?php endif; ?><style>
.chat-main.ml-main{display:flex;flex-direction:column;background:#f7f7f8;min-width:0;min-height:0;overflow:hidden}.chat-main.ml-main>.ml-wrap{box-sizing:border-box;width:100%;min-width:0;min-height:0;height:auto;flex:1 1 auto;max-width:1180px;margin:0 auto;padding:28px 24px 70px;overflow-x:hidden;overflow-y:auto}.ml-bar,.ml-tabs,.ml-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.ml-bar{justify-content:space-between;margin-bottom:18px}.ml-bar select{border:1px solid #dfe1e4;border-radius:10px;background:#fff;padding:10px;color:#202226}.ml-tabs{margin:12px 0 18px}.ml-btn{display:inline-flex;text-decoration:none;border:1px solid #dadde1;border-radius:10px;background:#fff;color:#202226;padding:9px 12px;font-weight:750;cursor:pointer}.ml-intake-link{min-height:44px;box-sizing:border-box;align-items:center}.ml-btn.primary,.ml-btn.active{background:#202226;color:#fff;border-color:#202226}.ml-btn:disabled{opacity:.5;cursor:default}.ml-grid{display:grid;gap:10px}.ml-row{background:#fff;border:1px solid #e1e3e6;border-radius:14px;padding:14px;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:14px}.ml-row h3{margin:0 0 4px}.ml-row p{margin:0;color:#74777e;font-size:13px}.ml-empty{padding:28px;background:#fff;border:1px dashed #d7d9dd;border-radius:14px;color:#74777e}@media(max-width:720px){.ml-row{grid-template-columns:1fr}.chat-main.ml-main>.ml-wrap{padding:20px 14px 60px}}
.ml-item{display:flex;align-items:center;gap:12px;overflow-wrap:anywhere;min-width:0}.ml-item>div{min-width:0}.ml-item img{width:60px;height:60px;object-fit:cover;border-radius:8px;flex:none}.ml-item .ml-caption{margin-top:4px;color:#466077;font-size:12px}.ml-row>.ml-actions{justify-content:end;max-width:580px}@media(max-width:1024px){.ml-row{grid-template-columns:minmax(0,1fr)}.ml-row>.ml-actions{justify-content:start;max-width:100%}}
</style></head><body><div class="chat-app"><?php $workspaceSidebarUser=$user;$workspaceSidebarActive='music_library';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?><div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div><main class="chat-main ml-main"><?php require __DIR__.'/includes/member-header.php'; ?><div class="ml-wrap">
<?php if(count($workspaces)>1): ?><div class="ml-bar"><form method="get"><label>Workspace <select name="workspace" onchange="this.form.submit()"><?php foreach($workspaces as $w): ?><option value="<?= (int)$w['id'] ?>" <?= (int)$w['id']===$workspaceId?'selected':'' ?>><?= e((string)$w['workspace_name']) ?><?= !empty($w['access_role'])?' · '.e((string)$w['access_role']):'' ?></option><?php endforeach; ?></select></label><input type="hidden" name="tab" value="<?= e($tab) ?>"><?php if($reviewMode): ?><input type="hidden" name="review" value="1"><?php endif; ?></form></div><?php endif; ?>
<?php if($notice): ?><p class="song-meta-notice" role="status"><?= e($notice) ?></p><?php endif; ?>
<?php if($error!==''&&!$showForm): ?><div class="song-editor-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<nav class="ml-tabs" aria-label="Music catalog views"><a class="ml-btn <?= $tab==='tracks'&&!$archived&&!$reviewMode?'active':'' ?>" href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab=tracks')) ?>">Songs</a><?php if($role!=='producer'): ?><a class="ml-btn <?= $tab==='albums'?'active':'' ?>" href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab=albums')) ?>">Albums<?= $reviewMode?'':' '.count($albums) ?></a><?php endif; ?><?php if($canTracks&&in_array($role,['owner','manager'],true)): ?><a class="ml-btn" href="<?= e(url('/vp3-builder.php?workspace='.$workspaceId)) ?>">VP3 Builder</a><?php endif; ?><?php if($canTracks): ?><a class="ml-btn <?= $reviewMode?'active':'' ?>" href="<?= e(music_song_review_url_v1($workspaceId,[])) ?>"<?= $reviewMode?' aria-current="page"':'' ?>>Review catalog</a><a class="ml-btn <?= $archived?'active':'' ?>" href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab=tracks&archived=1')) ?>">Archived songs</a><?php endif; ?><?php if($canTracks): ?><button type="button" class="ml-btn" id="musicFolderOpen" aria-haspopup="dialog" aria-controls="musicFolder"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M3 18V6a2 2 0 0 1 2-2h5l2 3h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/><path d="M12 16v-6m-3 3 3-3 3 3"/></svg> Map folder on computer</button><a class="ml-btn ml-intake-link" href="<?= e(url('/music-intake.php?workspace='.$workspaceId)) ?>">Add several songs</a><?php endif; ?><?php if($canEdit): ?><a class="ml-btn primary" href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab='.$tab.'&new=1#editor')) ?>">+ Add <?= $tab==='tracks'?'Song':'Album' ?></a><?php endif; ?></nav>
<?php if($canTracks)require __DIR__.'/includes/music-folder-dialog-v1.php'; ?>
<?php if($reviewMode): ?>
<section id="musicCatalogReview" class="mcr-review" data-catalog-review data-owner="<?= (int)$user['id'] ?>" data-workspace="<?= $workspaceId ?>" data-csrf="<?= e(csrf_token()) ?>" data-endpoint="<?= e(url('/api/music-catalog-review-v1.php')) ?>" data-library-url="<?= e(url('/music-library.php')) ?>" data-filters="<?= e(json_encode($reviewFilters,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}') ?>"><h1>Review catalog</h1><p role="status">Loading this workspace’s catalog review…</p><noscript>Enable JavaScript to search the catalog and review contributor changes. The existing song editor remains available from Tracks.</noscript></section>
<?php elseif(!$reviewEditor): ?>
<div class="ml-grid">
<?php if($tab==='tracks'): foreach($tracks as $track): ?>
<?php
$direct=(int)($track['cover_photo_id']??0);
$photo=$direct?:(int)($track['album_cover_photo_id']??0);
$coverId=$direct?(int)$track['id']:(int)($track['album_id']??0);
$seconds=(int)($track['duration_seconds']??0);
$caption=array_filter([empty($track['track_number'])?'':'Track '.(int)$track['track_number'],$track['genre']??'',
    $seconds?sprintf('%d:%02d',intdiv($seconds,60),$seconds%60):'',$direct?'Song artwork':($photo?'Album cover':'No cover')]);
?>
<article class="ml-row"><div class="ml-item">
<?php if($photo&&$coverId): ?><img loading="lazy" decoding="async" alt="" src="<?= e(url('/artist-music-image.php?type='.($direct?'track':'album').'&id='.$coverId.'&v='.$photo)) ?>"><?php endif; ?>
<div><h3><?= e((string)$track['title']) ?></h3><p><?= !empty($track['archived'])?'Archived':(!empty($track['is_published'])?'Published':'Draft') ?> · <?= e((string)(($track['album_title']??'')?:'Single / Unassigned')) ?><?= !empty($track['source_track_id'])?' · Studio linked':'' ?></p><p class="ml-caption"><?= e(implode(' · ',$caption)) ?></p></div></div><div class="ml-actions">
<?php if(!$archived&&($canProduction||$role==='producer')): ?><a class="ml-btn primary" href="<?= e(url('/music-studio.php?workspace='.$workspaceId.'&track='.(int)$track['id'])) ?>">Open Studio</a><a class="ml-btn" href="<?= e(url('/music-project-import.php?workspace='.$workspaceId.'&track='.(int)$track['id'])) ?>">Import REAPER</a><?php endif; ?>
<?php if($canTracks): ?><?php if(!$archived): ?><a class="ml-btn" href="<?= e(url('/music-file-repair.php?workspace='.$workspaceId.'&kind=catalog&id='.(int)$track['id'].'#replace-audio')) ?>">Replace audio</a><?php endif; ?><a class="ml-btn" href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab=tracks&edit='.(int)$track['id'].($archived?'&archived=1':'').'#editor')) ?>"><?= $archived?'Review / restore':'Edit song details' ?></a><?php endif; ?></div></article>
<?php endforeach; if(!$tracks): ?><div class="ml-empty"><?= $archived?'No archived songs in this workspace.':'No tracks are available in this workspace yet.' ?></div><?php endif; ?>
<?php else: foreach($albums as $album): ?><article class="ml-row"><div class="ml-item">
<?php if(!empty($album['cover_photo_id'])): ?><img loading="lazy" decoding="async" alt="" src="<?= e(url('/artist-music-image.php?type=album&id='.(int)$album['id'].'&v='.(int)$album['cover_photo_id'])) ?>"><?php endif; ?>
<div><h3><?= e((string)$album['title']) ?></h3><p><?= !empty($album['is_published'])?'Published':'Draft' ?> · <?= (int)$album['track_count'] ?> <?= (int)$album['track_count']===1?'song':'songs' ?><?= !empty($album['release_date'])?' · '.e((string)$album['release_date']):'' ?><?= empty($album['cover_photo_id'])?' · No cover':'' ?></p></div></div><div class="ml-actions"><?php if($canTracks&&in_array($role,['owner','manager'],true)): ?><a class="ml-btn" href="<?= e(url('/vp3-builder.php?workspace='.$workspaceId.'&release=album-'.(int)$album['id'])) ?>">Create .vp3</a><?php endif; ?><?php if($canAlbums): ?><a class="ml-btn" href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab=albums&edit='.(int)$album['id'].'#editor')) ?>">Edit</a><?php endif; ?></div></article><?php endforeach; if(!$albums): ?><div class="ml-empty">No albums are available in this workspace yet.</div><?php endif; endif; ?>
</div>
<?php endif; ?>
<?php if($showForm)music_song_catalog_editor_v1([
    'kind'=>$tab==='tracks'?'track':'album','values'=>$values,'editing'=>$editing,'revision'=>$revision,
    'workspace_id'=>$workspaceId,'state'=>$metadataState,'albums'=>$albums,'photos'=>$photos,'error'=>$error,
    'review_context'=>$reviewContext,'review_focus'=>$reviewFocus,
    'can_media'=>$canMedia,'prefix'=>'editor','reselect_files'=>$isPost&&!empty($_FILES['audio_file']['name']),
    'action_url'=>url('/music-library.php?workspace='.$workspaceId.'&tab='.$tab),
    'cancel_url'=>$reviewContext?music_song_review_url_v1($workspaceId,$reviewContext):url('/music-library.php?workspace='.$workspaceId.'&tab='.$tab.($archived?'&archived=1':'')),
    'reload_url'=>url('/music-library.php?workspace='.$workspaceId.'&tab='.$tab.'&edit='.$editId.($reviewContext?'&'.http_build_query(music_song_review_params_v1($reviewContext,$reviewFocus),'','&',PHP_QUERY_RFC3986):'').'#editor'),
]); ?>
</div></main></div><script src="<?= e(url('/assets/js/music-song-metadata-form-v1.js?v='.(int)filemtime(__DIR__.'/assets/js/music-song-metadata-form-v1.js'))) ?>" defer></script><?php if($reviewMode): ?><script src="<?= e(url('/assets/js/music-catalog-review-v1.js?v='.(int)filemtime(__DIR__.'/assets/js/music-catalog-review-v1.js'))) ?>" defer></script><?php endif; ?></body></html>
