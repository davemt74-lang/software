<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/music-intake-v1.php';
require_login();
$user=current_user();$pdo=db();
if(!$pdo){http_response_code(503);exit('Database unavailable.');}
$raw=$_GET['workspace']??null;
$workspaceKeys=0;
foreach(explode('&',(string)($_SERVER['QUERY_STRING']??'')) as $pair){$name=urldecode(explode('=',$pair,2)[0]);if($name==='workspace')$workspaceKeys++;elseif(str_starts_with($name,'workspace['))$workspaceKeys+=2;}
if(!is_string($raw)||!preg_match('/\A[1-9][0-9]{0,9}\z/D',$raw)||(float)$raw>2147483647||$workspaceKeys!==1){http_response_code(422);exit('Choose one exact Music Workspace to add songs.');}
$workspaceId=(int)$raw;
try{$scope=music_intake_scope_v1($pdo,$user,$workspaceId);}
catch(MusicIntakeUpgradeRequiredV1 $error){http_response_code(503);?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Music intake upgrade required</title></head><body><main><h1>Song intake needs a database upgrade</h1><p>An administrator must complete the Music Intake database upgrade before adding several songs.</p><a href="<?= e(url('/upgrade.php')) ?>">Open database upgrade</a></main></body></html><?php exit;}
catch(Throwable $error){http_response_code(403);exit('This Music Workspace is unavailable with your current access.');}
$albums=artist_music_v185_albums($pdo,$workspaceId,true);
$albumOptions=array_map(static fn(array $album):array=>['id'=>(int)$album['id'],'title'=>(string)$album['title']],$albums);
try{$scope=music_intake_scope_v1($pdo,$user,$workspaceId);}
catch(Throwable $error){http_response_code(403);exit('This Music Workspace is unavailable with your current access.');}
$config=['owner_user_id'=>(int)$user['id'],'workspace_id'=>$workspaceId,'csrf_token'=>csrf_token(),
    'endpoint'=>url('/api/music-intake-v1.php'),'stem_endpoint'=>url('/api/stem-direct-v79.php'),'albums'=>$albumOptions];
$memberHeaderUser=$user;$memberHeaderTitle='Add several songs';$memberHeaderSubtitle=$scope['workspace']['name'];$memberHeaderActions='';
$asset=static fn(string $path):string=>url($path.'?v='.(string)filemtime(__DIR__.$path));
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 | Add several songs</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>"><link rel="stylesheet" href="<?= e($asset('/assets/css/music-intake-v1.css')) ?>"></head><body>
<div class="chat-app"><?php $workspaceSidebarUser=$user;$workspaceSidebarActive='music_workspace';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?><div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
<main class="chat-main mi-main"><?php require __DIR__.'/includes/member-header.php'; ?><div class="mi-wrap">
<nav class="mi-nav" aria-label="Music intake navigation"><a class="mi-button" href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab=tracks')) ?>">Back to Music Library</a><a class="mi-button" href="<?= e(url('/music-workspace.php?workspace='.$workspaceId)) ?>">Workspace Home</a><a class="mi-button" href="<?= e(url('/vp3-builder.php?workspace='.$workspaceId)) ?>">VP3 Builder</a></nav>
<section id="musicIntake" data-music-intake data-config="<?= e(json_encode($config,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)) ?>">
<h1>Add several songs</h1><p role="status">Checking this workspace and saved uploads…</p><noscript>JavaScript is required to verify and resume song uploads. The existing single-song editor remains available in Music Library.</noscript>
</section></div></main></div>
<script src="<?= e($asset('/admin/stem-import-review-v79.js')) ?>" defer></script><script src="<?= e($asset('/admin/stem-browser-zip-v79.js')) ?>" defer></script><script src="<?= e($asset('/assets/js/music-intake-v1.js')) ?>" defer></script>
</body></html>
