<?php
declare(strict_types=1);
require __DIR__.'/fixtures/coding-canvas-images-v1.php';
$owner=['id'=>1,'is_active'=>1];$checks=0;$calls=0;$expectedSource=null;
function gallery_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function gallery_deny(int $code,callable $fn,string $label):void{try{$fn();}catch(Throwable $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;gallery_check(true,$label);return;}throw new RuntimeException('Expected denial: '.$label);}
function gallery_transport($url,$body,$key):array{
    $GLOBALS['calls']++;
    if($GLOBALS['expectedSource']!==null){$uri=$body['images'][0]['image_url']??'';gallery_check($url==='https://api.openai.com/v1/images/edits'
        &&hash('sha256',base64_decode(substr($uri,strpos($uri,',')+1)))===$GLOBALS['expectedSource'],'A carried image uses only its original verified bytes for editing');}
    return image_fixture_response_v1($body['size']);
}
function gallery_job(array $app,array $grant,string $prompt):array{return vp3_coding_canvas_images_generate_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],agent_event_uuid_v1920(),['prompt'=>$prompt]);}
function gallery_view(array $app,array $grant,string $id,bool $advance=false):array{return vp3_coding_canvas_images_view_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$id,$advance,'gallery_transport');}
function gallery_edit(array $app,array $grant,string $source,string $prompt):array{return vp3_coding_canvas_images_edit_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],agent_event_uuid_v1920(),['source'=>$source,'prompt'=>$prompt]);}
function gallery_catalog(array $app,array $grant):array{return vp3_coding_canvas_image_reuse_catalog_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token']);}
function gallery_save(array $app,array $grant,string $token,array $selected):array{return vp3_coding_canvas_image_reuse_save_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$token,$selected);}
function gallery_list(array $app,array $grant):array{return vp3_coding_canvas_images_list_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token']);}
if(($argv[1]??'')==='--race'){
    $app=vp3_coding_canvas_read_v1($pdo,$owner,7,$argv[2],2);$grant=vp3_coding_canvas_images_settings_v1($pdo,$app['canvas'],$app['revision']);
    try{gallery_save($app,$grant,$argv[3],[$argv[4]]);echo '200';}catch(RuntimeException $e){if($e->getCode()!==409)throw $e;echo '409';}exit;
}
try{
    $app=canvas_images_fixture_app();$id=$app['canvas']['id'];$grant=canvas_images_fixture_settings($app,['edit_enabled'=>true,'daily_limit'=>20]);
    $original=gallery_job($app,$grant,'Original cactus in a red pot');$original=gallery_view($app,$grant,$original['id'],true);
    $another=gallery_job($app,$grant,'Original cactus in a blue pot');$another=gallery_view($app,$grant,$another['id'],true);
    $assetCount=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();$before=$calls;
    $draft=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Image gallery update',['html'=>'<h1>Updated image app</h1>','css'=>'','js'=>''],[],0,null,1);
    $app=vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,2,$draft['state']['revision']);$app=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,2,1);
    $grant=canvas_images_fixture_settings($app,['edit_enabled'=>true,'daily_limit'=>20]);
    gallery_check(gallery_list($app,$grant)===[],'A revised app cannot silently inherit any previous image');
    gallery_deny(404,fn()=>gallery_edit($app,$grant,$original['id'],'Change unapproved older image'),'Unapproved older output cannot become an edit reference');
    $catalog=gallery_catalog($app,$grant);gallery_check(count($catalog['rows'])===2&&$catalog['selected']===[],'Only earlier outputs of the same private app appear for owner review');
    $pixels=vp3_coding_canvas_image_reuse_pixels_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$original['id']);
    gallery_check($pixels['id']===$original['id']&&str_starts_with($pixels['data'],'data:image/png;base64,'),'The owner can preview an earlier result before approving it');
    gallery_deny(422,fn()=>gallery_save($app,$grant,$catalog['revision_token'],[$original['id'],$original['id']]),'A selection cannot contain duplicate identities');
    gallery_deny(422,fn()=>gallery_save($app,$grant,$catalog['revision_token'],[12]),'A Media Library asset ID cannot replace a saved image identity');
    $saved=gallery_save($app,$grant,$catalog['revision_token'],[$original['id']]);
    gallery_check($saved['selected']===[$original['id']]&&$calls===$before&&(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$assetCount,
        'Approving an earlier image creates no copies, provider calls or charges');
    gallery_deny(409,fn()=>gallery_save($app,$grant,$catalog['revision_token'],[$another['id']]),'A stale owner selection cannot overwrite a newer approval');
    $list=gallery_list($app,$grant);gallery_check(count($list)===1&&$list[0]['id']===$original['id']&&$list[0]['source_revision']===1,'The app sees exactly the explicitly approved older image');
    $pixels=vp3_coding_canvas_images_pixels_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$original['id']);
    gallery_check($pixels['id']===$original['id'],'Current-version private display reuses the original canonical identity');
    $expectedSource=hash('sha256',base64_decode(substr($pixels['data'],strpos($pixels['data'],',')+1)));
    $variant=gallery_edit($app,$grant,$original['id'],'Make a new white pot in this revised app');$variant=gallery_view($app,$grant,$variant['id'],true);
    gallery_check($variant['source_id']===$original['id']&&$variant['source_revision']===2&&$variant['image_available'],'A new variation belongs to the revised app and retains its source lineage');
    $pending=gallery_edit($app,$grant,$original['id'],'An edit revoked before its dispatch');$before=$calls;
    $saved=gallery_save($app,$grant,$saved['revision_token'],[]);
    vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$pending['id']),'gallery_transport');
    gallery_check($calls===$before,'Removing an earlier-image approval withdraws a queued reference edit without dispatch');
    gallery_deny(404,fn()=>gallery_view($app,$grant,$original['id']),'Removing approval blocks the older image from current app reads');
    gallery_check(gallery_view($app,$grant,$variant['id'])['image_available'],'Removing a source approval preserves the already reviewed new variant');
    $emptyToken=$saved['revision_token'];
    $saved=gallery_save($app,$grant,$saved['revision_token'],[$original['id']]);
    $queued=gallery_edit($app,$grant,$original['id'],'An old request across removal and reapproval');
    $saved=gallery_save($app,$grant,$saved['revision_token'],[]);
    gallery_deny(409,fn()=>gallery_save($app,$grant,$emptyToken,[$another['id']]),'Returning to an empty selection does not revive a stale review token');
    $saved=gallery_save($app,$grant,$saved['revision_token'],[$original['id']]);$before=$calls;
    vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$queued['id']),'gallery_transport');
    gallery_check($calls===$before,'Removing and reapproving the same image never revives its previously queued edit');
    $retained=gallery_edit($app,$grant,$original['id'],'An edit whose source stays approved');
    $saved=gallery_save($app,$grant,$saved['revision_token'],[$original['id'],$another['id']]);
    gallery_check(gallery_view($app,$grant,$retained['id'],true)['image_available'],'Adding another image preserves the unchanged source grant for an existing edit');
    $saved=gallery_save($app,$grant,$saved['revision_token'],[]);
    $other=canvas_images_fixture_app();$otherGrant=canvas_images_fixture_settings($other,['edit_enabled'=>true]);$otherCatalog=gallery_catalog($other,$otherGrant);
    gallery_deny(404,fn()=>gallery_save($other,$otherGrant,$otherCatalog['revision_token'],[$original['id']]),'A different Canvas cannot approve or discover this app’s images');
    gallery_deny(403,fn()=>vp3_coding_canvas_image_reuse_catalog_v1($pdo,['id'=>2,'is_active'=>1],7,11,$id,2,$grant['revision_token']),'A different owner cannot browse image continuity');
    $saved=gallery_save($app,$grant,$saved['revision_token'],[$original['id']]);
    $off=canvas_images_fixture_settings($app,['edit_enabled'=>false,'daily_limit'=>20]);
    gallery_check(gallery_view($app,$off,$original['id'])['image_available'],'Approved image viewing does not require permission to create edits');
    gallery_deny(403,fn()=>gallery_edit($app,$off,$original['id'],'An edit without editing permission'),'Image reuse does not enable editing authority');
    gallery_deny(409,fn()=>gallery_save($app,$grant,$saved['revision_token'],[]),'A stale image permission token cannot change approved sources');
    $grant=canvas_images_fixture_settings($app,['edit_enabled'=>true,'phone_enabled'=>false,'daily_limit'=>20]);
    $settings=vp3_coding_canvas_images_settings_v1($pdo,$app['canvas'],$app['revision']);
    gallery_check($settings['phone_enabled']===false&&$settings['automatic_triggers']===[],'Reusing sources never enables phone or automatic execution');
    $before=$calls;$usage=count($GLOBALS['imageUsage']);
    $late=gallery_edit($app,$grant,$original['id'],'A source revoked while the provider is running');
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$owner,7,11,$id,2);$token=vp3_coding_canvas_image_reuse_token_v1($pdo,$ctx,vp3_coding_canvas_image_reuse_rows_v1($pdo,$ctx));
    $out=vp3_coding_canvas_images_view_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$late['id'],true,
        function($url,$body,$key)use($app,$grant,$token){$result=gallery_transport($url,$body,$key);gallery_save($app,$grant,$token,[]);return $result;});
    gallery_check(!$out['image_available']&&$calls===$before+1&&count($GLOBALS['imageUsage'])===$usage+1,'An in-flight revocation retains paid usage without publishing its unapproved result');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $catalog=gallery_catalog($app,$grant);$workers=[];putenv('VP3_CANVAS_IMAGES_ROOT='.STONEFELLOW_ROOT);
        foreach([$original['id'],$another['id']] as $generation){$process=proc_open([PHP_BINARY,__FILE__,'--race',$id,$catalog['revision_token'],$generation],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$workers[]=[$process,$pipes];}
        $codes=[];foreach($workers as [$process,$pipes]){$codes[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);foreach($pipes as $pipe)fclose($pipe);if(proc_close($process)!==0)throw new RuntimeException($error);}
        sort($codes);gallery_check($codes===['200','409']&&count(gallery_catalog($app,$grant)['selected'])===1,'Native MySQL serializes competing owner approvals and rejects the stale selection');
    }
    $catalog=gallery_catalog($app,$grant);gallery_save($app,$grant,$catalog['revision_token'],[$original['id']]);
    $q=$pdo->prepare('SELECT output_asset_id FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=?');$q->execute([$original['id']]);$asset=media_studio_asset((int)$q->fetchColumn(),$owner);$path=STONEFELLOW_ROOT.'/'.$asset['file_path'];rename($path,$path.'.hold');
    $catalog=gallery_catalog($app,$grant);$row=array_values(array_filter($catalog['rows'],fn($row)=>$row['id']===$original['id']));
    gallery_check(count($row)===1&&$row[0]['available']===false,'A missing approved image remains visible for owner removal');
    gallery_check(gallery_save($app,$grant,$catalog['revision_token'],[])['selected']===[],'The owner can remove a broken approval without reading or generating its image');rename($path.'.hold',$path);
    define('VP3_PHONE_AGENT_NATIVE_V1',true);
    gallery_deny(403,fn()=>gallery_catalog($app,$grant),'Paired phone code cannot browse unapproved earlier-version images');
    gallery_deny(403,fn()=>gallery_save($app,$grant,$saved['revision_token'],[]),'A connected phone cannot change owner source approvals');
    echo "Canvas image gallery: $checks checks passed (".$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).").\n";
}finally{if(is_dir(STONEFELLOW_ROOT)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f)$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());rmdir(STONEFELLOW_ROOT);}}
