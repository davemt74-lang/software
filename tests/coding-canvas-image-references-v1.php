<?php
declare(strict_types=1);
require __DIR__.'/fixtures/coding-canvas-images-v1.php';
$owner=['id'=>1,'is_active'=>1];$checks=0;$calls=0;$expectedSource=null;
function check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function denied(int $code,callable $fn,string $label): void{
    try{$fn();}catch(Throwable $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;check(true,$label);return;}
    throw new RuntimeException('Expected denial: '.$label);
}
function generate(array $app,array $grant,array $options=[]): array{
    return vp3_coding_canvas_images_generate_v1(db(),$GLOBALS['owner'],(int)$app['canvas']['agent_id'],(int)$app['canvas']['conversation_id'],
        $app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],agent_event_uuid_v1920(),$options+['prompt'=>'A green cactus']);
}
function edit(array $app,array $grant,mixed $source,?string $request=null,array $options=[]): array{
    return vp3_coding_canvas_images_edit_v1(db(),$GLOBALS['owner'],(int)$app['canvas']['agent_id'],(int)$app['canvas']['conversation_id'],
        $app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$request??agent_event_uuid_v1920(),$options+['source'=>$source,'prompt'=>'Keep this cactus and make the pot white']);
}
function complete(array $app,array $grant,array $job,?callable $transport=null): array{
    return vp3_coding_canvas_images_view_v1(db(),$GLOBALS['owner'],(int)$app['canvas']['agent_id'],(int)$app['canvas']['conversation_id'],
        $app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$job['id'],true,$transport??'transport');
}
function transport($url,$body,$key): array{
    $GLOBALS['calls']++;
    check($body['n']===1&&$body['quality']==='medium','Each edit keeps the canonical one-image medium-quality policy');
    if($GLOBALS['expectedSource']===null)check($url==='https://api.openai.com/v1/images/generations'&&!isset($body['images']),'A normal app generation retains the fixed generation endpoint');
    else{
        check($url==='https://api.openai.com/v1/images/edits'&&count($body['images'])===1,'An approved app edit uses the existing fixed edit endpoint');
        $uri=$body['images'][0]['image_url'];$bytes=base64_decode(substr($uri,strpos($uri,',')+1),true);
        check(is_string($bytes)&&hash_equals($GLOBALS['expectedSource'],hash('sha256',$bytes)),'Only the exact approved private reference bytes reach the provider');
    }
    $response=image_fixture_response_v1($body['size'],2);$response['data']=[$response['data'][$GLOBALS['calls']%2]];
    $response['usage']=['input_tokens'=>20,'output_tokens'=>200,'total_tokens'=>220];return $response;
}
function asset(array $job): array{
    $q=db()->prepare('SELECT output_asset_id FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=?');$q->execute([$job['id']]);
    return media_studio_asset((int)$q->fetchColumn(),$GLOBALS['owner']);
}
function source_hash(array $job): string{return hash_file('sha256',STONEFELLOW_ROOT.'/'.asset($job)['file_path']);}
if(($argv[1]??'')==='--race'){
    $app=vp3_coding_canvas_read_v1($pdo,$owner,7,$argv[2],1);$grant=vp3_coding_canvas_images_settings_v1($pdo,$app['canvas'],$app['revision']);
    echo edit($app,$grant,$argv[3],options:['automatic'=>['trigger'=>'event','key'=>'shared-edit']])['id'];exit;
}
try{
    $app=canvas_images_fixture_app();$id=$app['canvas']['id'];$grant=canvas_images_fixture_settings($app,['daily_limit'=>20]);
    check($grant['edit_enabled']===false,'Upgraded and new image grants do not silently authorize reference edits');
    denied(422,fn()=>canvas_images_fixture_settings($app,['edit_enabled'=>1]),'Edit permission must be an explicit owner boolean');
    $original=generate($app,$grant);$original=complete($app,$grant,$original);$originalAsset=asset($original);$originalHash=source_hash($original);
    denied(403,fn()=>edit($app,$grant,$original['id']),'An app cannot edit even its own saved output without the separate permission');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20,'edit_enabled'=>true,'automatic_triggers'=>['event','timer'],'timer_interval_seconds'=>60]);
    foreach([42,'https://example.test/photo.png','data:image/png;base64,AA==',null,'attached:wrong'] as $bad)
        denied(422,fn()=>edit($app,$grant,$bad),'The app cannot supply a Media Library asset ID, URL, pixels or malformed reference');
    $other=canvas_images_fixture_app(true,8,12);$otherGrant=canvas_images_fixture_settings($other,['edit_enabled'=>true]);
    denied(404,fn()=>edit($other,$otherGrant,$original['id']),'Reference selection cannot cross another app, Agent or private Chat');
    denied(403,fn()=>vp3_coding_canvas_images_edit_v1($pdo,['id'=>2,'is_active'=>1],7,11,$id,1,$grant['revision_token'],agent_event_uuid_v1920(),
        ['source'=>$original['id'],'prompt'=>'A foreign edit']),'A different account cannot select the private source');
    $request=agent_event_uuid_v1920();$first=edit($app,$grant,$original['id'],$request);
    check($first['operation']==='edit'&&$first['source_id']===$original['id'],'The durable edit identifies its original without exposing an asset ID');
    check(edit($app,$grant,$original['id'],$request)['id']===$first['id']&&edit($app,$grant,$original['id'])['id']===$first['id'],'Lost admission and active double clicks recover the original edit');
    denied(409,fn()=>edit($app,$grant,$original['id'],$request,['prompt'=>'A different edit']),'An existing request identity cannot change the reviewed edit prompt');
    $expectedSource=$originalHash;$first=complete($app,$grant,$first);
    check($first['image_available']&&$first['saved_to_library'],'A reference edit completes through the canonical private asset and receipt path');
    check(asset($first)['id']!==$originalAsset['id']&&source_hash($original)===$originalHash,'Editing creates a new immutable asset and preserves the original bytes');
    check(!array_intersect(['asset_id','reference','image_url','bytes','reference_json','prompt'],array_keys($first)),'The app receives only safe status and lineage');
    $expectedSource=source_hash($first);$second=edit($app,$grant,$first['id']);$second=complete($app,$grant,$second);
    check($second['source_id']===$first['id']&&source_hash($original)===$originalHash,'Further edits preserve a reusable chain of original and variant versions');
    $automatic=['automatic'=>['trigger'=>'event','key'=>'scene:12']];$expectedSource=$originalHash;
    $auto=edit($app,$grant,$original['id'],options:$automatic);$auto=complete($app,$grant,$auto);$before=$calls;
    check(edit($app,$grant,$original['id'],options:$automatic)['id']===$auto['id']&&$calls===$before,'Automatic edit reloads and fresh client request UUIDs reuse one paid identity');
    denied(409,fn()=>edit($app,$grant,$first['id'],options:$automatic),'An automatic identity cannot switch to a different reference');
    denied(409,fn()=>generate($app,$grant,['prompt'=>'Keep this cactus and make the pot white']+$automatic),'A generated image cannot impersonate an automatic edit identity');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20,'edit_enabled'=>false]);
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20,'edit_enabled'=>true]);
    check(edit($app,$grant,$original['id'],options:$automatic)['id']===$auto['id']&&$calls===$before,'Permission changes retain the exact completed edit rather than charging again');
    $queued=edit($app,$grant,$original['id'],options:['prompt'=>'An edit revoked before dispatch']);
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20,'edit_enabled'=>false]);
    vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$queued['id']),'transport');
    check($calls===$before,'Revoking edit permission before dispatch makes no provider call');
    check(complete($app,$grant,$first)['image_available'],'Revoking edits keeps already reviewed originals and variants readable');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20,'edit_enabled'=>true]);
    $late=edit($app,$grant,$original['id'],options:['prompt'=>'An edit revoked during dispatch']);
    $assets=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();$usage=count($GLOBALS['imageUsage']);
    denied(409,fn()=>complete($app,$grant,$late,function($url,$body,$key)use($app){
        $result=transport($url,$body,$key);canvas_images_fixture_settings($app,['daily_limit'=>20,'edit_enabled'=>false]);return $result;
    }),'A stale app host cannot publish a late edit after permission changes');
    check((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$assets&&count($GLOBALS['imageUsage'])===$usage+1,
        'An in-flight edit records real usage while withholding an unapproved result');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20,'edit_enabled'=>true]);
    $path=STONEFELLOW_ROOT.'/'.$originalAsset['file_path'];$bytes=file_get_contents($path);file_put_contents($path,str_replace('IDAT','JDAT',$bytes));
    denied(422,fn()=>edit($app,$grant,$original['id']),'Tampered reference bytes cannot reach a new provider attempt');file_put_contents($path,$bytes);
    // An ordinary owner-uploaded photo becomes a reference only through the existing explicit attachment flow.
    $photoBytes=base64_decode(image_fixture_response_v1()['data'][0]['b64_json']);$root=media_studio_ensure_user_root(1);$file=$root.'/approved-photo.png';file_put_contents($file,$photoBytes);
    $q=$pdo->prepare("INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at)
        VALUES(1,'photo','Approved product photo','image/png',?,?,0,'upload','{}',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $q->execute(['private/user-media/1/approved-photo.png',strlen($photoBytes)]);$photo=(int)$pdo->lastInsertId();
    $raw=vp3_coding_canvas_require_row_v1($pdo,1,7,$id);$manifest=vp3_coding_canvas_library_image_manifest_v1($pdo,$raw,1);
    $attached=vp3_coding_canvas_library_image_save_v1($pdo,$owner,7,11,$id,1,$manifest['token'],$photo);
    check($attached['revision']['id']===2&&$attached['canvas']['active_revision']===1,'Changing an active reference creates a reviewable draft and preserves the running app');
    check(complete($app,$grant,$original)['image_available'],'The previous active app retains its reviewed images while a reference draft is prepared');
    $manifest=vp3_coding_canvas_library_image_manifest_v1($pdo,$raw,2);
    vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,2,$attached['state']['revision'],$manifest['token']);
    $app=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,2,1,$manifest['token']);
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20,'edit_enabled'=>true]);
    $source='attached:'.$manifest['token'];$expectedSource=hash('sha256',$photoBytes);
    denied(409,fn()=>edit($app,$grant,'attached:'.str_repeat('0',64)),'A stale attached-photo token cannot select a replacement image');
    $photoEdit=edit($app,$grant,$source);$photoEdit=complete($app,$grant,$photoEdit);
    check($photoEdit['image_available']&&$photoEdit['source_id']===$source&&file_get_contents($file)===$photoBytes,'An explicitly attached photo can be edited while preserving the original upload');
    $pending=edit($app,$grant,$source,options:['prompt'=>'A photo changed before execution']);$before=$calls;file_put_contents($file,str_replace('IDAT','JDAT',$photoBytes));
    vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$pending['id']),'transport');
    check($calls===$before,'Changed or removed attached-photo bytes withdraw queued editing authority');file_put_contents($file,$photoBytes);
    $expectedSource=null;$historyApp=canvas_images_fixture_app();$historyGrant=canvas_images_fixture_settings($historyApp,['daily_limit'=>20]);$all=[];
    for($i=0;$i<14;$i++){$job=generate($historyApp,$historyGrant,['prompt'=>'History image '.$i]);$all[]=complete($historyApp,$historyGrant,$job)['id'];}
    $page=vp3_coding_canvas_images_list_v1($pdo,$owner,7,11,$historyApp['canvas']['id'],1,$historyGrant['revision_token']);
    $older=vp3_coding_canvas_images_list_v1($pdo,$owner,7,11,$historyApp['canvas']['id'],1,$historyGrant['revision_token'],$page[count($page)-1]['id']);
    check(count($page)===12&&count($older)===2&&count(array_unique(array_column([...$page,...$older],'id')))===14,
        'Private history can page back to earlier results without dropping or repeating versions');
    denied(404,fn()=>vp3_coding_canvas_images_list_v1($pdo,$owner,7,11,$historyApp['canvas']['id'],1,$historyGrant['revision_token'],$original['id']),
        'History cursors cannot cross app/version scope');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $race=canvas_images_fixture_app();$raceGrant=canvas_images_fixture_settings($race,['edit_enabled'=>true,'automatic_triggers'=>['event'],'daily_limit'=>2]);
        $base=generate($race,$raceGrant);$base=complete($race,$raceGrant,$base);$workers=[];
        putenv('VP3_CANVAS_IMAGES_ROOT='.STONEFELLOW_ROOT);
        for($i=0;$i<2;$i++){$process=proc_open([PHP_BINARY,__FILE__,'--race',$race['canvas']['id'],$base['id']],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$workers[]=[$process,$pipes];}
        $ids=[];foreach($workers as [$process,$pipes]){$ids[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);foreach($pipes as $pipe)fclose($pipe);if(proc_close($process)!==0)throw new RuntimeException($error);}
        check($ids[0]===$ids[1]&&preg_match('/^[a-f0-9-]{36}$/',$ids[0])===1,'Concurrent native MySQL automatic edits share one reference and canonical job');
    }
    echo "Canvas image references: $checks checks passed (".$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).").\n";
}finally{
    if(is_dir(STONEFELLOW_ROOT)){$files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($files as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}
}
