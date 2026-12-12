<?php
declare(strict_types=1);
require __DIR__.'/fixtures/coding-canvas-images-v1.php';
$checks=0;$calls=0;$owner=['id'=>1,'is_active'=>1];
function check(bool $value,string $label): void{if(!$value)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function denied(int $code,callable $call,string $label): void{
    try{$call();}catch(Throwable $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;check(true,$label);return;}
    throw new RuntimeException('Expected denial: '.$label);
}
function generate(array $app,array $grant,?string $request=null,array $options=[]): array{
    return vp3_coding_canvas_images_generate_v1(db(),$GLOBALS['owner'],(int)$app['canvas']['agent_id'],(int)$app['canvas']['conversation_id'],
        $app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$request??agent_event_uuid_v1920(),$options+['prompt'=>'A green cactus in a blue ceramic pot']);
}
function view(array $app,array $grant,string $id,bool $advance=false,?callable $transport=null): array{
    return vp3_coding_canvas_images_view_v1(db(),$GLOBALS['owner'],(int)$app['canvas']['agent_id'],(int)$app['canvas']['conversation_id'],
        $app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$id,$advance,$transport);
}
function transport(string $url,array $body,string $key): array{
    $GLOBALS['calls']++;check($url==='https://api.openai.com/v1/images/generations'&&$body['n']===1&&$body['quality']==='medium','App jobs use the existing fixed provider route, one image and medium quality');
    return image_fixture_response_v1($body['size'],$body['n']);
}
if(($argv[1]??'')==='--race'){
    try{
        $raceApp=vp3_coding_canvas_read_v1($pdo,$owner,7,$argv[2],1);
        $raceGrant=vp3_coding_canvas_images_settings_v1($pdo,$raceApp['canvas'],$raceApp['revision']);
        generate($raceApp,$raceGrant,$argv[3],['prompt'=>'Racing cactus '.$argv[3]]);echo 'QUEUED';
    }catch(Throwable $error){if(in_array($error->getCode(),[409,429],true))echo 'BLOCKED';else throw $error;}
    exit;
}
try{
    vp3_coding_canvas_schema_v1($pdo);check(vp3_coding_canvas_images_ready_v1($pdo),'Repeated upgrade installs the new permission and provenance schema');
    $app=canvas_images_fixture_app();$id=$app['canvas']['id'];$grant=vp3_coding_canvas_images_settings_v1($pdo,$app['canvas'],$app['revision']);
    check(!$grant['enabled']&&!$grant['phone_enabled'],'New and existing apps have no silent image or phone generation grant');
    denied(403,fn()=>generate($app,$grant),'Disabled apps cannot admit paid image work');
    $draft=canvas_images_fixture_app(false);
    denied(409,fn()=>canvas_images_fixture_settings($draft),'Draft or untested previews cannot enable real generation');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>2]);$epoch=$grant['grant_generation'];
    denied(409,fn()=>vp3_coding_canvas_images_settings_save_v1($pdo,$owner,7,11,$id,1,str_repeat('0',64),['enabled'=>true,'phone_enabled'=>false,'daily_limit'=>5]),'Stale permission edits do not overwrite a newer grant');
    denied(422,fn()=>canvas_images_fixture_settings($app,['daily_limit'=>21]),'Request cap is bounded before any paid work');
    foreach([['prompt'=>'short','count'=>4],['prompt'=>'short','quality'=>'high'],['prompt'=>'short','url'=>'https://example.test'],['prompt'=>'ab'],['prompt'=>'short','size'=>'4k']] as $bad)
        denied(422,fn()=>generate($app,$grant,null,$bad),'Unsupported generation options cannot widen the app permission');
    $request=agent_event_uuid_v1920();$job=generate($app,$grant,$request);$gid=$job['id'];
    check($job['status']==='queued'&&$calls===0,'A button request admits one durable queued job without blocking on the provider');
    check(generate($app,$grant,$request)===$job,'An uncertain admission recovers the exact saved request');
    check(generate($app,$grant)['id']===$gid,'An active duplicate click with the same prompt recovers the existing app job');
    denied(409,fn()=>generate($app,$grant,$request,['prompt'=>'A different picture']),'An idempotency key cannot be reused with a different prompt');
    check((int)$pdo->query('SELECT COUNT(*) FROM vp3_coding_canvas_image_requests_v1')->fetchColumn()===1,'Failed admissions leave no orphan provenance records or daily-limit reservations');
    check(!array_intersect(['prompt','model','asset','asset_url','config_json','canvas_app','lease_token'],array_keys($job)),'The app projection withholds provider routes, prompts, file paths and workflow secrets');
    $other=canvas_images_fixture_app(true,8,12);$otherGrant=canvas_images_fixture_settings($other);
    denied(404,fn()=>view($other,$otherGrant,$gid),'Another app and Agent cannot read this app job');
    denied(403,fn()=>vp3_coding_canvas_images_view_v1($pdo,['id'=>2,'is_active'=>1],7,11,$id,1,$grant['revision_token'],$gid),'A different account cannot inspect private app images');
    $sourceRow=vp3_image_row_v1($pdo,$owner,$gid);
    try{vp3_coding_canvas_image_job_source_v1($pdo,$owner,$sourceRow,json_decode($sourceRow['config_json'],true));}
    catch(Throwable $error){throw new RuntimeException('Frozen app source failed: '.($error->getPrevious()?->getMessage()??$error->getMessage()),0,$error);}
    $done=view($app,$grant,$gid,true,'transport');
    check($done['status']==='completed'&&$done['image_available']&&$done['saved_to_library']&&$calls===1,'One canonical provider completion makes the verified saved image available immediately');
    $pixels=vp3_coding_canvas_images_pixels_v1($pdo,$owner,7,11,$id,1,$grant['revision_token'],$gid);
    check(str_starts_with($pixels['data'],'data:image/png;base64,')&&$pixels['id']===$gid,'Only the trusted host retrieves the exact private PNG');
    $bound=$pdo->query('SELECT * FROM vp3_coding_canvas_image_requests_v1')->fetch();
    check(hash_equals($bound['output_hash'],hash('sha256',base64_decode(substr($pixels['data'],22))))&&$bound['output_asset_id']>0,'Output identity and content hash commit with the canonical image receipt');
    view($app,$grant,$gid,true,'transport');check($calls===1,'Status reads and repeated advancement cannot repeat paid generation');
    $current=vp3_coding_canvas_read_v1($pdo,$owner,7,$id,1);
    vp3_coding_canvas_save_state_v1($pdo,$owner,7,$id,1,$current['state']['revision'],['title'=>'A saved app note']);
    check(view($app,$grant,$gid)['image_available'],'Normal app-data writes preserve the tested active image permission');
    $job2=generate($app,$grant,null,['prompt'=>'A second cactus']);
    $grant2=canvas_images_fixture_settings($app,['daily_limit'=>3]);
    check($grant2['grant_generation']===$epoch&&$grant2['revision_token']!==$grant['revision_token'],'Limit edits retain approved execution authority and invalidate stale settings tokens');
    denied(409,fn()=>view($app,$grant,$job2['id']),'Old app hosts must reopen after image settings change');
    view($app,$grant2,$job2['id'],true,'transport');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>2]);
    denied(429,fn()=>generate($app,$grant),'Rolling per-app request limit applies across revisions and grant toggles');
    $off=canvas_images_fixture_settings($app,['enabled'=>false,'daily_limit'=>2]);
    denied(403,fn()=>view($app,$off,$gid),'Turning permission off withdraws private image access from the app');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>3]);
    check(view($app,$grant,$gid)['image_available'],'Re-enabling the same exact app version restores its verified saved history');
    $job3=generate($app,$grant,null,['prompt'=>'A third cactus']);$before=$calls;
    $off=canvas_images_fixture_settings($app,['enabled'=>false,'daily_limit'=>3]);
    $row=vp3_image_row_v1($pdo,$owner,$job3['id']);vp3_image_tick_v1($pdo,$owner,$row,'transport');
    check($calls===$before&&vp3_image_view_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$job3['id']))['status']==='failed','Revocation before dispatch spends no credits and publishes no output');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>6]);
    $late=generate($app,$grant,null,['prompt'=>'A late cactus']);$assets=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();$usage=count($GLOBALS['imageUsage']);
    $lateTransport=function($url,$body,$key)use($app){$result=transport($url,$body,$key);canvas_images_fixture_settings($app,['enabled'=>false,'daily_limit'=>6]);return $result;};
    denied(403,fn()=>view($app,$grant,$late['id'],true,$lateTransport),'A revoked host receives no completion projection after provider I/O');
    check((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$assets&&count($GLOBALS['imageUsage'])===$usage+1,'Revocation after provider dispatch records actual usage but withholds asset and receipt publication');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>8]);
    $stale=generate($app,$grant,null,['prompt'=>'A stale cactus']);
    $new=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Revised image lab',['html'=>'<h1>Revised app</h1>','css'=>'','js'=>''],[],0,null,1);
    $new=vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,2,$new['state']['revision']);vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,2,1);
    $before=$calls;vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$stale['id']),'transport');
    check($calls===$before,'Activating a new app revision invalidates the old queued image before dispatch');
    denied(403,fn()=>view($app,$grant,$gid),'A former active version cannot retain a paid runtime capability');
    $oldVersion=vp3_coding_canvas_read_v1($pdo,$owner,7,$id,1);
    vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,1,$oldVersion['state']['revision']);
    $restored=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,1,2);
    check(view($restored,$grant,$gid)['image_available'],'Restoring the exact previously approved app version restores its own existing images');
    $pixels=vp3_coding_canvas_images_pixels_v1($pdo,$owner,7,11,$id,1,$grant['revision_token'],$gid);
    $asset=media_studio_asset((int)$bound['output_asset_id'],$owner);$path=STONEFELLOW_ROOT.'/'.$asset['file_path'];$saved=file_get_contents($path);
    file_put_contents($path,str_replace('IDAT','JDAT',$saved));
    denied(409,fn()=>vp3_coding_canvas_images_pixels_v1($pdo,$owner,7,11,$id,1,$grant['revision_token'],$gid),'Private file tampering cannot display different bytes under the saved output identity');file_put_contents($path,$saved);
    $queued=generate($restored,$grant,null,['prompt'=>'An abandoned cactus']);canvas_images_fixture_settings($restored,['enabled'=>false,'daily_limit'=>8]);
    $unblocked=generate($other,$otherGrant);
    check($unblocked['status']==='queued','Revoked app work is reconciled before admitting an independent owner image request');
    check(vp3_image_view_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$queued['id']))['status']==='cancelled','Reconciliation withdraws the exact stale app job without replaying its provider');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        agent_job_cancel_v1900($pdo,$owner,(int)vp3_image_row_v1($pdo,$owner,$unblocked['id'])['run_id']);
        $raceApp=canvas_images_fixture_app();canvas_images_fixture_settings($raceApp,['daily_limit'=>1]);$running=[];
        for($index=0;$index<2;$index++){$process=proc_open([PHP_BINARY,__FILE__,'--race',$raceApp['canvas']['id'],agent_event_uuid_v1920()],
            [1=>['pipe','w'],2=>['pipe','w']],$pipes);$running[]=[$process,$pipes];}
        $results=[];foreach($running as [$process,$pipes]){$results[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);
            fclose($pipes[1]);fclose($pipes[2]);if(proc_close($process)!==0)throw new RuntimeException($error);}
        sort($results);check($results===['BLOCKED','QUEUED'],'Concurrent native MySQL admissions serialize the daily cap and canonical active slot');
        $q=$pdo->prepare('SELECT COUNT(*) FROM vp3_coding_canvas_image_requests_v1 WHERE canvas_id=?');$q->execute([$raceApp['canvas']['id']]);
        check((int)$q->fetchColumn()===1,'A losing MySQL admission leaves no binding or extra daily request');
    }
    echo "Canvas image generation: $checks checks passed (".$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).").\n";
}finally{
    if(is_dir(STONEFELLOW_ROOT)){$files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($files as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}
}
