<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_login();
require_once __DIR__.'/includes/stem-import-media.php';
require_once __DIR__.'/includes/music-file-repair.php';
$user=current_user();$pdo=db();
if(!$pdo){http_response_code(503);exit('Database unavailable.');}
$workspaceId=max(0,(int)($_GET['workspace']??0));$catalogId=max(0,(int)($_GET['track']??0));$legacyId=max(0,(int)($_GET['source_track']??0));
if($workspaceId<1||($catalogId<1&&$legacyId<1)){http_response_code(400);exit('Choose a saved Music Library track first.');}
try{
    if(!has_permission('account.access',$user))throw new RuntimeException('Account access is unavailable.');
    if($catalogId>0){
        if(!music_workspace_resources_v330_can_access($pdo,$workspaceId,$user))throw new RuntimeException('Workspace access is required.');
        $catalog=music_workspace_resources_v330_catalog_track($pdo,$workspaceId,$catalogId);
        if(!$catalog)throw new RuntimeException('The saved song is unavailable.');
        $sourceId=(int)($catalog['source_track_id']??0);
        $query=$pdo->prepare('SELECT * FROM tracks WHERE id=? AND workspace_id=? LIMIT 1');$query->execute([$sourceId,$workspaceId]);$track=$query->fetch();$query->closeCursor();
        if(!$track){
            http_response_code(409);?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Review this song’s Studio link</title></head><body><main><h1>Review this song’s Studio link</h1><p>The saved production track is unavailable. Open the song details to review its mapping before importing a project.</p><a href="<?= e(url('/music-library.php?workspace='.$workspaceId.'&tab=tracks&edit='.$catalogId.'#editor')) ?>">Open song details</a></main></body></html><?php exit;
        }
        if(!music_workspace_resources_v330_can_manage_track($pdo,$track,$user))throw new RuntimeException('Production access is required.');
    }
    else{$target=music_file_repair_target($pdo,$workspaceId,$user,'source',$legacyId);$track=$target['source'];}
    if(!can_manage_track_production($track,$user))throw new RuntimeException('Production access is required.');
}catch(Throwable $e){http_response_code(403);exit('This track is not available for project import.');}
$sourceId=(int)$track['id'];$project=stem_project_for_track($sourceId);$stems=stems_for_track($sourceId);
$checks=[];
foreach($stems as $stem){
    $resolved=stem_media_v229_resolve_path(STONEFELLOW_ROOT,(string)$stem['file_path']);
    $inspection=!empty($resolved['ok'])?stem_media_v229_inspect_file((string)$resolved['path']):['ok'=>false];
    $checks[]=['name'=>(string)$stem['file_name'],'ok'=>!empty($inspection['ok'])];
}
$rppReady=false;
if($project){
    $base=realpath(STONEFELLOW_ROOT.'/uploads/projects');
    $rpp=realpath(STONEFELLOW_ROOT.'/'.ltrim((string)($project['rpp_file_path']??''),'/'));
    $rppReady=$base&&$rpp&&str_starts_with($rpp,rtrim($base,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)&&is_file($rpp)&&is_readable($rpp)&&filesize($rpp)>0;
}
if(!has_permission('account.access',$user)){http_response_code(403);exit('This track is not available for project import.');}
$back=$catalogId>0?url('/music-library.php?workspace='.$workspaceId.'&edit='.$catalogId.'#editor'):url('/music-file-repair.php?workspace='.$workspaceId);
$self=url('/music-project-import.php?workspace='.$workspaceId.($catalogId>0?'&track='.$catalogId:'&source_track='.$legacyId));
$studio=url('/admin/stems.php?track='.$sourceId.'&return='.rawurlencode($self));
$memberHeaderUser=$user;$memberHeaderTitle='REAPER project';$memberHeaderSubtitle=(string)$track['title'];$memberHeaderActions='';
$browserZipConfig=['endpoint'=>url('/api/stem-direct-v79.php'),'trackId'=>$sourceId,'workspaceId'=>$workspaceId,'ownerUserId'=>(int)$user['id'],'csrf'=>csrf_token(),'chunkBytes'=>stem_chunk_bytes(),'maxBytes'=>stem_max_package_bytes(),'track'=>$track,'hasExisting'=>(bool)$project,'reviewBeforeSave'=>true,'requireProject'=>true,'musicLibrary'=>true,'agentVoiceEnabled'=>function_exists('member_agent_voice_enabled')&&member_agent_voice_enabled($user),'successUrl'=>$studio];
$importAsset=static fn(string $path):string=>url($path.'?v='.(string)filemtime(__DIR__.$path));
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 | REAPER project</title><link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>"><link rel="stylesheet" href="<?= e($importAsset('/music-import-progress-v1.css')) ?>"><style>
.project-main [hidden]{display:none!important}.project-main{display:flex;flex-direction:column;min-height:0;overflow:hidden;background:#f7f7f8;min-width:0}.project-wrap{flex:1;min-height:0;overflow-y:auto;width:100%;max-width:960px;margin:0 auto;padding:24px 20px 70px}.project-card{background:white;border:1px solid #dfe1e4;border-radius:16px;padding:22px;margin:16px 0}.project-card h2{margin-top:0}.project-actions{display:flex;flex-wrap:wrap;gap:10px;margin:16px 0}.project-btn{display:inline-flex;align-items:center;justify-content:center;padding:11px 15px;border:1px solid #ccc;border-radius:9px;background:white;color:#202226;text-decoration:none;font:inherit;cursor:pointer}.project-btn.primary{background:#202226;color:white}.project-card input[type=file]{max-width:100%;min-height:44px}.project-btn{min-height:44px;box-sizing:border-box}.project-recovery-select{box-sizing:border-box;min-inline-size:0;max-inline-size:100%;width:100%;min-height:44px;padding:10px;border:1px solid #bdccde;border-radius:9px;background:#fff;color:#233047;font:inherit;white-space:nowrap;text-overflow:ellipsis;overflow:hidden}.project-card p,.project-card li{line-height:1.6;overflow-wrap:anywhere}.project-progress{height:8px;background:#eee;border-radius:8px;overflow:hidden;margin:12px 0}.project-progress span{display:block;background:#25785b;height:100%;width:0}.project-status{white-space:pre-wrap;overflow-wrap:anywhere}.project-status.error{color:#a32323}.project-card small{color:#60646a}.project-files{padding-left:20px}.project-method{margin-top:22px;padding-top:14px;border-top:1px solid #e4e8eb}.project-method h3{margin:0 0 8px}.project-direct-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.project-direct-grid label{display:block;font-weight:600;margin-bottom:8px}.project-direct-grid input{width:100%}.project-method small{display:block;margin-top:9px}@media(max-width:600px){.project-direct-grid{grid-template-columns:1fr}}@media(max-width:600px){.project-wrap{padding:12px 12px 65px}.project-card{padding:16px}.project-actions>*{flex:1 1 150px}}
</style></head><body><div class="chat-app"><?php $workspaceSidebarUser=$user;$workspaceSidebarActive='music_workspace';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?><div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div><main class="chat-main project-main"><?php require __DIR__.'/includes/member-header.php'; ?><div class="project-wrap"><div class="project-actions"><a class="project-btn" href="<?= e($back) ?>">Back to song</a><a class="project-btn" href="<?= e($studio) ?>">Open Stem Studio</a></div>
<section class="project-card"><h2><?= e((string)$track['title']) ?></h2><p>Attach a REAPER project to this existing song. Its listening audio, artwork and visibility stay as saved.</p>
<?php if($project): ?><p><strong>Saved project:</strong> <?= e((string)$project['project_name']) ?> · <?= count($stems) ?> active stems<?= !empty($project['tempo_bpm'])?' · '.e((string)$project['tempo_bpm']).' BPM':'' ?> · <?= e((string)($project['time_signature']??'')) ?></p><p>REAPER project file: <?= $rppReady?'Available':'Missing or unreadable — import a complete package' ?></p><p>Last imported: <?= e((string)($project['imported_at']??'')) ?></p><ul class="project-files"><?php foreach($checks as $check): ?><li><?= e($check['name']) ?> — <?= $check['ok']?'Audio available':'Missing or unreadable audio — restore this file or import a complete package' ?></li><?php endforeach; ?></ul><?php else: ?><p>No REAPER project has been imported for this song yet.</p><?php endif; ?></section>
<section class="project-card" aria-labelledby="project-upload-title"><h2 id="project-upload-title"><?= $project?'Replace REAPER project':'Add REAPER project' ?></h2><p>Upload one <strong>REAPER project package (.zip)</strong> containing the <strong>.rpp project and all exported MP3 stems</strong>. The importer automatically unpacks the project, verifies each stem, and prepares the song for the Stem Editor. An .rpp alone references audio files; it does not contain the MP3 recordings.</p><p>The browser verifies the ZIP and uploads the project and stems in small chunks. Pause retains uploaded files until their displayed expiry. After a reload, reselect the original ZIP and choose Resume; reopening only checks saved progress. Review the parsed instruments, tempo, plugins and stem mapping, then choose <strong>Save Import</strong>. Cancel Import keeps the current project. A full-screen progress view reports each file and stage, and Agent Voice announces important milestones when enabled.</p>
<label for="stemZipInput">REAPER project + MP3 stems package (.zip)</label><br><input id="stemZipInput" type="file" accept=".zip,application/zip"><div class="project-actions"><button type="button" id="stemUploadButton" class="project-btn primary">Upload REAPER package</button><button type="button" id="stemUploadCancel" class="project-btn" hidden>Cancel upload</button></div>
<div id="stemUploadProgress" hidden><div class="project-progress"><span id="stemUploadProgressBar"></span></div><strong id="stemUploadProgressText"></strong></div><p id="stemUploadStatus" class="project-status" role="status" aria-live="polite"></p><small>Maximum package: <?= number_format(stem_max_package_bytes()/1048576) ?> MB, up to 96 stems. Original REAPER plugins are described and mapped where supported; they are not installed in the browser.</small></section>
<section class="project-card"><h2>Talk about the project</h2><p>After importing, select <strong>Open in Stem Editor</strong> to work with the song and its stems. You can also ask Longfellow: “Tell me about the REAPER project for <?= e((string)$track['title']) ?>.” Imported project details are available through the existing production tools, and the import appears in Agent Brain activity.</p><a class="project-btn" href="<?= e(url('/chat.php')) ?>">Open Chat</a></section>
</div></main></div>
<div id="musicImportOverlay" class="vp3-music-import-overlay" data-state="idle" hidden><section class="vp3-music-import-dialog" role="dialog" aria-modal="true" aria-labelledby="musicImportTitle" aria-describedby="musicImportPhase">
<div class="vp3-music-import-heading"><span class="vp3-music-import-spinner" aria-hidden="true"></span><h2 id="musicImportTitle">Importing REAPER project</h2></div><p class="vp3-music-import-intro">The original song audio and saved project stay unchanged until the new import is confirmed.</p>
<p id="musicImportPhase" class="vp3-music-import-phase" role="status" aria-live="polite">Preparing files…</p><div id="musicImportTrack" class="vp3-music-import-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="Overall import progress"><span id="musicImportBar"></span></div><p id="musicImportCounts" class="vp3-music-import-counts"></p>
<ol id="musicImportItems" class="vp3-music-import-items" aria-label="Individual file progress"></ol><p id="musicImportError" class="vp3-music-import-error" role="alert" hidden></p>
<div class="vp3-music-import-actions"><button id="musicImportCancel" type="button">Cancel upload</button><button id="musicImportRetry" type="button" class="primary" hidden>Retry upload</button><button id="musicImportClose" type="button" hidden>Close</button><a id="musicImportView" class="primary" href="<?= e($studio) ?>" hidden>Open in Stem Editor</a></div>
</section></div>
<script>window.STONEFELLOW_BROWSER_ZIP=<?= json_encode($browserZipConfig,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES) ?>;</script><script src="<?= e($importAsset('/admin/stem-import-review-v79.js')) ?>"></script><script src="<?= e($importAsset('/music-import-progress-v1.js')) ?>"></script><script src="<?= e($importAsset('/admin/stem-browser-zip-v79.js')) ?>"></script></body></html>
