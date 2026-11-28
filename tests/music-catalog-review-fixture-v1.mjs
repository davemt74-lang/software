import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {musicSongFixture} from './music-song-metadata-api-v1.mjs';

const repository=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
export const catalogReviewProtocol='vp3_music_catalog_review_v1';
export const catalogReviewRoute='/api/music-catalog-review-v1.php';
const literal=value=>`json_decode(base64_decode('${Buffer.from(JSON.stringify(value)).toString('base64')}'),true,512,JSON_THROW_ON_ERROR)`;

/** Actual metadata host, canonical writer, HTTP review controller and native
 * Library/editor. Authentication and unrelated member chrome are inherited or
 * isolated host adapters. No catalog-review or writer response is mocked. */
export async function startMusicCatalogReviewFixture({install=true,seed=true}={}){
  const oldPhp=process.env.PHP_BINARY;
  if(process.env.VP3_PHP_BINARY)process.env.PHP_BINARY=process.env.VP3_PHP_BINARY;
  let f;
  try{f=await musicSongFixture();}finally{if(oldPhp===undefined)delete process.env.PHP_BINARY;else process.env.PHP_BINARY=oldPhp;}
  try{
    const files=['api/music-catalog-review-v1.php','includes/music-catalog-review-v1.php','includes/music-catalog-review-destination-v1.php','includes/agent-media-playback-secret-v1.php',
      'tests/fixtures/music-catalog-review-v1.php','music-catalog-review.php','music-library.php','music-file-repair.php',
      'includes/music-song-metadata-form-v1.php','includes/music-workspace-resources-v331.php',
      'assets/js/music-song-metadata-form-v1.js','assets/css/music-song-metadata-form-v1.css',
      'chat.css','member-shell-v77.js','chat-header-ui.css','member-page-scroll.css','agent-ui-v034.css','stonefellow-ui.css'];
    for(const file of files){const target=path.join(f.root,file);fs.mkdirSync(path.dirname(target),{recursive:true});fs.copyFileSync(path.join(repository,file),target);}
    for(const file of ['assets/js/music-catalog-review-v1.js','assets/css/music-catalog-review-v1.css']){
      const target=path.join(f.root,file);fs.mkdirSync(path.dirname(target),{recursive:true});
      if(fs.existsSync(path.join(repository,file)))fs.copyFileSync(path.join(repository,file),target);
    }
    // The inherited host adapts permission resolution, so including permissions.php
    // would redeclare that adapter. Load its exact pure visibility-list helper.
    const visibility=fs.readFileSync(path.join(repository,'includes/permissions.php'),'utf8').match(/^function visibility_options\(\): array\s*\{[\s\S]*?^\}/m)?.[0];
    assert.ok(visibility,'Production visibility options helper must be available');
    fs.appendFileSync(path.join(f.root,'includes/bootstrap.php'),`
require_once __DIR__.'/music-workspace-resources-v331.php';
require_once __DIR__.'/music-catalog-review-v1.php';
$GLOBALS['musicSongTestPermissionResolver']=static fn(string $permission,?array $user):bool=>$user!==null
    &&in_array($permission,['account.access','chat.access'],true)&&empty($_SERVER['HTTP_X_TEST_ACCOUNT_DENIED']);
function require_login():void{if(!current_user()){http_response_code(401);exit('Please sign in.');}}
function role_label(string $role):string{return ucfirst($role);}
${visibility}
`);
    // The same isolated member chrome seam used by native listening fixtures:
    // real member layout CSS, navigation runtime and content page are preserved.
    fs.writeFileSync(path.join(f.root,'includes/workspace-sidebar-v82.php'),`<link rel="stylesheet" href="/agent-ui-v034.css">
<aside id="chatSidebar" class="chat-sidebar workspace-main-sidebar" data-shell-active="music_workspace"><div class="chat-sidebar-top"><a class="chat-brand" href="/music-library.php?workspace=1">VP3</a><button class="chat-icon-button mobile-only" id="closeChatSidebar" type="button" aria-label="Close menu">×</button></div><div class="chat-sidebar-sections"><nav class="chat-sidebar-nav" aria-label="VP3 workspace navigation"><a class="chat-sidebar-nav-link active" href="/music-library.php?workspace=1&review=1" aria-current="page"><span>♫</span><strong>Music Library</strong></a></nav></div></aside>`);
    fs.writeFileSync(path.join(f.root,'includes/member-header.php'),`<header class="chat-topbar member-header" data-member-header data-shell-active="music_workspace"><button class="chat-icon-button mobile-only" id="openChatSidebar" type="button" aria-label="Open VP3 navigation" aria-controls="chatSidebar">☰</button><div class="chat-topbar-title member-header-title"><strong><?= e($memberHeaderTitle??'Music Library') ?></strong><span><?= e($memberHeaderSubtitle??'') ?></span></div></header><link rel="stylesheet" href="/chat-header-ui.css" data-member-header-ui><link rel="stylesheet" href="/member-page-scroll.css" data-member-page-scroll><script src="/member-shell-v77.js" data-member-shell-runtime defer></script>`);
    // Existing metadata unit seeds omit legacy production-file columns that the
    // real repair destination reads. Add those host fields, not review stubs.
    f.run("db()->exec(\"ALTER TABLE track_stems ADD COLUMN file_path TEXT NOT NULL DEFAULT ''; ALTER TABLE track_stems ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1; ALTER TABLE track_projects ADD COLUMN rpp_file_path TEXT NOT NULL DEFAULT '';\");");
    f.run('music_song_metadata_v1_install(db());');
    if(install)f.run('vp3_music_catalog_review_schema_v1(db());');
    const fixtureSeed=seed?JSON.parse(f.run(`require STONEFELLOW_ROOT.'/tests/fixtures/music-catalog-review-v1.php';echo json_encode(music_catalog_review_fixture_v1(db()),JSON_THROW_ON_ERROR);`)):null;
    const execute=(sql,params=[])=>f.run(`$q=db()->prepare(${literal(sql)});$q->execute(${literal(params)});`);
    const readDb=(sql,params=[])=>JSON.parse(f.run(`$q=db()->prepare(${literal(sql)});$q->execute(${literal(params)});echo json_encode($q->fetchAll(),JSON_THROW_ON_ERROR);`));
    const post=(action,input={},options={})=>f.postJson(catalogReviewRoute,{protocol:catalogReviewProtocol,workspace_id:1,action,...input},options);
    const review=async(action,input={},options={})=>{const response=await post(action,input,options);return {status:response.status,data:await f.json(response),headers:response.headers};};
    const coreSnapshot=()=>Object.fromEntries(Object.entries(f.snapshot()).filter(([table])=>!table.startsWith('music_catalog_review_')));
    const coreDigest=()=>JSON.parse(f.run(`$out=[];
foreach(db()->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table){
 if(str_starts_with($table,'music_catalog_review_'))continue;
 $hash=hash_init('sha256');$count=0;$q=db()->query('SELECT * FROM '.$table.' ORDER BY rowid');
 while(($row=$q->fetch(PDO::FETCH_ASSOC))!==false){hash_update($hash,json_encode($row,JSON_THROW_ON_ERROR));$count++;}
 $out[$table]=['rows'=>$count,'sha256'=>hash_final($hash)];
}echo json_encode($out,JSON_THROW_ON_ERROR);`));
    const getMetadata=id=>JSON.parse(f.run(`echo json_encode(music_song_metadata_v1_get(db(),1,${Number(id)},current_user()),JSON_THROW_ON_ERROR);`));
    const catalogInput=(id,extra={})=>JSON.parse(f.run(`echo json_encode(music_song_test_input(${Number(id)},${literal(extra)}),JSON_THROW_ON_ERROR);`));
    const selectChange=(ids=fixtureSeed.shared_recording_ids,replacement={kind:'existing',party_id:fixtureSeed.target_party.party_id},fields=['writers'],source=fixtureSeed.source_credit)=>({
      selection:{recording_ids:ids},change:{operation:'replace_party',from_party_id:source.party_id,fields,replacement},
    });
    const addPaging=({count=1005,prefix='Paging evidence'}={})=>JSON.parse(f.run(`
$ids=[];$prefix=${literal(prefix)};$total=${Number(count)};$pdo=db();$user=current_user();$pdo->beginTransaction();
try{for($i=0;$i<$total;$i++){
 $title=$prefix.' '.str_pad((string)$i,4,'0',STR_PAD_LEFT);
 $id=music_catalog_write($pdo,1,$user,'track','save',['title'=>$title,'visibility'=>'members','is_published'=>0,'request_key'=>'catalog-paging-'.substr(hash('sha256',$title),0,48)]);
 if($i<$total-1){
  $catalog=artist_music_v185_track($pdo,1,$id);$audio='/uploads/artist-music/1/legacy.wav';
  $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET audio_path=? WHERE id=? AND workspace_id=1')->execute([$audio,$id]);
  $pdo->prepare('UPDATE tracks SET audio_path=? WHERE id=? AND workspace_id=1')->execute([$audio,(int)$catalog['source_track_id']]);
  $catalog=artist_music_v185_track($pdo,1,$id);$recording=music_song_metadata_v1_get($pdo,1,$id,$user);
  music_catalog_write($pdo,1,$user,'track','save',['id'=>$id,'title'=>$title,'visibility'=>'members','is_published'=>0,'revision'=>music_catalog_revision($catalog),'metadata_revision'=>$recording['revision']]);
 }
 $ids[]=$id;
}$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
echo json_encode($ids,JSON_THROW_ON_ERROR);`));
    assert.ok(f.csrf&&f.cookie,'Actual fixture session must be initialized');
    return {...f,seed:fixtureSeed,execute,readDb,post,review,coreSnapshot,coreDigest,getMetadata,catalogInput,selectChange,addPaging,
      install:()=>f.run('vp3_music_catalog_review_schema_v1(db());'),get logs(){return f.logs;}};
  }catch(error){f.close();throw error;}
}
