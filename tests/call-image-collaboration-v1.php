<?php
declare(strict_types=1);
require __DIR__.'/fixtures/call-images-v1.php';
$checks=0;$calls=0;
function review_job_test_v1(): array{return db()->query('SELECT * FROM agent_image_generations_v1 ORDER BY run_id DESC LIMIT 1')->fetch();}
function review_complete_test_v1(array $row,?callable $inspect=null): array{
    return vp3_image_tick_v1(db(),$GLOBALS['owner'],$row,static function($url,$body,$key)use($inspect):array{
        $GLOBALS['calls']++;if($inspect)$inspect($url,$body);return image_fixture_response_v1($body['size']);
    });
}
function review_context_test_v1(array $row): array{
    $scope=vp3_phone_agent_workspace_scope_v1(db(),null,$GLOBALS['token'],$GLOBALS['device']);
    $r=vp3_call_image_sql_v1(db(),'SELECT item_ref FROM vp3_call_image_requests_v1 WHERE generation_id=?',[$row['generation_id']])->fetch();
    return ['scope'=>$scope,'resolved'=>vp3_phone_agent_workspace_item_v1(db(),$scope,$r['item_ref'])];
}
function review_input_test_v1(array $row,string $action,array $fields=[]): array{return ['action'=>$action,'owner_key'=>'1','csrf_token'=>'fixture','generation_id'=>$row['generation_id']]+$fields;}
function review_enable_test_v1(array $ctx,bool $references=false): void{call_image_settings_test_v1($ctx,['enabled'=>true,'send_to_phone'=>true,'reference_enabled'=>$references,'expected_revision'=>0]);}
function review_reapprove_test_v1():void{
    vp3_phone_agent_device_grant_v1(db(),$GLOBALS['owner'],$GLOBALS['d'],['device_id'=>$GLOBALS['device'],'generation'=>1,
        'expected_revision'=>(int)vp3_phone_agent_workspace_enrollment_v1(db(),1,$GLOBALS['device'])['revision'],'enabled'=>true,'confirmed'=>true,'agent_id'=>7,'notifications_enabled'=>false],time());
}
try{
    extract(call_image_setup_v1());
    if(!is_dir(STONEFELLOW_ROOT))mkdir(STONEFELLOW_ROOT,0700,true);session_save_path(STONEFELLOW_ROOT);session_id('call-review-'.bin2hex(random_bytes(8)));session_start();
    $_SESSION=['csrf_token'=>'fixture','phone_agent_workspace_key_v1'=>bin2hex(random_bytes(32))];$_COOKIE['vp3_phone_device_v1']=$token;
    call_image_check(vp3_call_image_revision_plan_v1('Agent, make the background darker')['operation']==='revise','The natural spoken background request is a concrete revision');
    foreach(['Make it blue','Agent, maybe later, make it blue','Agent, make it blue and send it to someone','Agent, remove my emails','Agent, use https://example.com as a photo'] as $text)
        call_image_check(vp3_call_image_revision_plan_v1($text)===null,'Discussion, links and unrelated tools cannot admit image work: '.$text);
    $empty=call_image_fixture_v1();review_enable_test_v1($empty);
    call_image_deny(409,fn()=>call_image_request_test_v1($empty,'Agent, make it darker'),'A vague revision without an available image cannot queue paid work');
    $ctx=call_image_fixture_v1();review_enable_test_v1($ctx);call_image_request_test_v1($ctx,'Agent, create an image of a mountain');$first=review_job_test_v1();
    review_complete_test_v1($first);$context=review_context_test_v1($first);
    $opened=vp3_phone_agent_native_image_v1($pdo,$context,review_input_test_v1($first,'get'));
    call_image_check(!isset($_SESSION['user_id'])&&str_contains($opened['generation']['asset']['url'],'workspace_image=1'),'Anonymous approved phones get a cookie-scoped image file URL');
    $asset=$opened['generation']['asset'];parse_str((string)parse_url($asset['url'],PHP_URL_QUERY),$query);
    ob_start();vp3_call_image_native_file_v1($pdo,$context,$query);$pixels=ob_get_clean();
    call_image_check(hash('sha256',$pixels)===hash('sha256',vp3_image_reference_source_v1($pdo,$owner,$asset['id'])['bytes']),'The exact native image-file reader returns the delivered PNG bytes without owner login');
    $bad=$query;$bad['image_file']=999999;call_image_deny(404,fn()=>vp3_call_image_native_file_v1($pdo,$context,$bad),'A guessed owner asset cannot replace the delivered image');
    $bad=$query;$bad['call_version']=agent_event_uuid_v1920();call_image_deny(404,fn()=>vp3_call_image_native_file_v1($pdo,$context,$bad),'A different image job is outside this phone card');
    $base=vp3_image_reference_source_v1($pdo,$owner,$asset['id']);
    call_image_request_test_v1($ctx,'Agent, make the background darker',2);$revision=review_job_test_v1();$config=json_decode($revision['config_json'],true);
    call_image_check($config['reference']['asset_id']===$asset['id']&&$config['reference']['sha256']===$base['sha256'],'A spoken revision freezes the exact original image and its content hash');
    $result=review_complete_test_v1($revision,static function($url,$body)use($base):void{
        call_image_check(str_ends_with($url,'/images/edits'),'A revision uses the existing image editing provider endpoint');
        call_image_check($body['images'][0]['image_url']==='data:'.$base['mime_type'].';base64,'.base64_encode($base['bytes']),'Only the selected frozen raster enters the editing request');
    });
    if($result['status']!=='completed')throw new RuntimeException('Revision failed: '.($result['message']??$result['status']));
    call_image_check($result['status']==='completed'&&$calls===2,'One generation and one revision complete with two provider calls');
    $g=vp3_call_image_grant_v1($pdo,$ctx['id']);$view=vp3_call_image_review_view_v1($pdo,$owner,$g,$context['scope']);
    call_image_check(count($view['versions'])===2&&$view['selected_id']===$revision['generation_id'],'Both completed versions remain available and the new result becomes selected');
    $selected=call_image_request_test_v1($ctx,'Agent, use the first version',3);
    call_image_check($selected['state']==='speak'&&str_contains($selected['text'],'Version 1')&&$calls===2,'A spoken version choice offers a protected confirmation without generating another image');
    call_image_check(vp3_call_image_review_row_v1($pdo,$g)['selected_generation_id']===$first['generation_id'],'The spoken first-version choice changes the exact saved selection after the paid cap');
    $voice=vp3_operator_voice_prepare_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],3,$selected['text'],$selected['proof'],false,time(),static fn():string=>str_repeat("\0",64000),null,$ctx['participation']);
    call_image_check($voice['state']==='ready'&&$calls===2,'The version-choice confirmation passes the real protected speech admission without another image call');
    vp3_operator_voice_claim_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],3,$voice['turn_token'],time(),$ctx['participation']);
    vp3_operator_voice_finish_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],3,$voice['turn_token'],time());
    $review=vp3_call_image_review_row_v1($pdo,$g);$input=review_input_test_v1($first,'call_select',['expected_revision'=>(int)$review['revision'],'request_id'=>agent_event_uuid_v1920(),'selected_id'=>$revision['generation_id']]);
    vp3_phone_agent_native_image_v1($pdo,$context,$input);$saved=vp3_call_image_review_row_v1($pdo,$g);
    vp3_phone_agent_native_image_v1($pdo,$context,$input);
    call_image_check(vp3_call_image_review_row_v1($pdo,$g)['revision']===$saved['revision'],'A lost phone selection reply reuses its durable receipt without another state change');
    $changed=$input;$changed['selected_id']=$first['generation_id'];call_image_deny(409,fn()=>vp3_phone_agent_native_image_v1($pdo,$context,$changed),'Reusing a review request ID with another version is rejected');
    $changed=$input;$changed['request_id']=agent_event_uuid_v1920();call_image_deny(409,fn()=>vp3_phone_agent_native_image_v1($pdo,$context,$changed),'A stale phone review cannot overwrite the current choice');

    $ctx=call_image_fixture_v1();review_enable_test_v1($ctx);call_image_request_test_v1($ctx,'Agent, create an image of a cactus');$first=review_job_test_v1();review_complete_test_v1($first);$context=review_context_test_v1($first);
    $g=vp3_call_image_grant_v1($pdo,$ctx['id']);$state=vp3_call_image_review_row_v1($pdo,$g);
    $input=review_input_test_v1($first,'call_revise',['expected_revision'=>(int)$state['revision'],'request_id'=>agent_event_uuid_v1920(),'prompt'=>'Make it look like a watercolor painting']);
    $before=$calls;
    $GLOBALS['imageFixtureTransactionObserver']=static function()use($pdo):void{
        $count=(int)$pdo->query("SELECT COUNT(*) FROM vp3_call_image_review_actions_v1 WHERE generation_id IS NOT NULL")->fetchColumn();
        if($count>0)throw new RuntimeException('simulated interrupted progress response',599);
    };
    call_image_deny(599,fn()=>vp3_phone_agent_native_image_v1($pdo,$context,$input),'A progress-post interruption can happen after durable image admission');
    unset($GLOBALS['imageFixtureTransactionObserver']);
    $queued=vp3_phone_agent_native_image_v1($pdo,$context,$input);$revision=review_job_test_v1();
    call_image_check($queued['queued']['id']===$revision['generation_id']&&$calls===$before,'Explicit phone feedback queues the existing Image Specialist without synchronous provider work');
    $repeat=vp3_phone_agent_native_image_v1($pdo,$context,$input);
    call_image_check(review_job_test_v1()['generation_id']===$revision['generation_id']&&$calls===$before,'Retrying the same phone feedback cannot create or charge for another image');
    $forged=$input;$forged['asset_id']=999;call_image_deny(403,fn()=>vp3_phone_agent_native_image_v1($pdo,$context,$forged),'Phone feedback cannot inject an owner Media asset ID');
    $pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=0,revision=revision+1 WHERE device_id=?')->execute([$device]);
    $done=review_complete_test_v1($revision);
    call_image_check($done['status']==='failed'&&$calls===$before,'Revoking the phone before dispatch prevents paid work requested by that phone');
    call_image_deny(403,fn()=>vp3_call_image_native_file_v1($pdo,$context,$query),'Revoking a phone also blocks its existing private image URLs');
    review_reapprove_test_v1();

    $ctx=call_image_fixture_v1();review_enable_test_v1($ctx,true);call_image_request_test_v1($ctx,'Agent, create an image of a garden');$first=review_job_test_v1();review_complete_test_v1($first);$context=review_context_test_v1($first);$g=vp3_call_image_grant_v1($pdo,$ctx['id']);
    $upload=['action'=>'begin','media_type'=>'photo','mime_type'=>'image/png','source'=>'call_reference','file_size'=>'200'];
    $bad=$upload;$bad['file_size']=(string)(4*1024*1024+1);call_image_deny(422,fn()=>vp3_phone_agent_native_action_v1($pdo,$context,'media',$bad),'Oversized caller photos are denied before upload starts');
    $bad=$upload;$bad['mime_type']='image/svg+xml';call_image_deny(422,fn()=>vp3_phone_agent_native_action_v1($pdo,$context,'media',$bad),'Caller uploads accept only the supported raster types');
    call_image_deny(403,fn()=>vp3_phone_agent_native_action_v1($pdo,$context,'media',['action'=>'browse','type'=>'photo']),'Caller photo permission does not expose the owner Media Library');
    call_image_deny(403,fn()=>vp3_phone_agent_native_action_v1($pdo,$context,'media',['action'=>'finish','token'=>str_repeat('a',32)]),'A caller cannot finish an upload outside this native image card');
    $state=vp3_call_image_review_row_v1($pdo,$g);$photo=base64_decode(image_fixture_response_v1()['data'][0]['b64_json']);$root=media_studio_ensure_user_root(1);file_put_contents($root.'/caller-photo.png',$photo);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->sqliteCreateFunction('NOW',fn()=>gmdate('Y-m-d H:i:s'));
    $photoId=media_studio_create_asset($owner,'photo','image/png','private/user-media/1/caller-photo.png',strlen($photo),'Caller photo','call_reference');
    $binding=['call_grant'=>$g['grant_id'],'review_revision'=>(int)$state['revision'],'file_size'=>strlen($photo)];
    vp3_call_image_reference_upload_v1($pdo,$context,$binding,['asset'=>['id'=>$photoId]]);$attached=vp3_call_image_review_row_v1($pdo,$g);
    call_image_check($attached['selected_generation_id']===null&&json_decode($attached['reference_json'],true)['asset_id']===$photoId,'Only a verified photo from the exact call upload becomes the next image base');
    vp3_call_image_reference_upload_v1($pdo,$context,$binding,['asset'=>['id'=>$photoId]]);
    call_image_check(vp3_call_image_review_row_v1($pdo,$g)['revision']===$attached['revision'],'A lost photo-attachment reply cannot attach it twice');
    call_image_deny(409,fn()=>vp3_call_image_reference_upload_v1($pdo,$context,$binding,['asset'=>['id'=>$asset['id']]]),'An earlier owned generated image is not a caller upload');
    $bad=$binding;$bad['call_grant']=str_repeat('a',64);call_image_deny(409,fn()=>vp3_call_image_reference_upload_v1($pdo,$context,$bad,['asset'=>['id'=>$photoId]]),'An upload from another grant cannot attach to the current call');
    $secondPhoto=media_studio_create_asset($owner,'photo','image/png','private/user-media/1/caller-photo.png',strlen($photo),'Second caller photo','call_reference');
    $newBinding=$binding;$newBinding['review_revision']=(int)$attached['revision'];vp3_call_image_reference_upload_v1($pdo,$context,$newBinding,['asset'=>['id'=>$secondPhoto]]);
    $thirdPhoto=media_studio_create_asset($owner,'photo','image/png','private/user-media/1/caller-photo.png',strlen($photo),'Third caller photo','call_reference');
    $newBinding['review_revision']=(int)vp3_call_image_review_row_v1($pdo,$g)['revision'];
    call_image_deny(429,fn()=>vp3_call_image_reference_upload_v1($pdo,$context,$newBinding,['asset'=>['id'=>$thirdPhoto]]),'The server enforces the two-photo call allowance');
    call_image_deny(429,fn()=>vp3_phone_agent_native_action_v1($pdo,$context,'media',$upload),'An exhausted photo allowance also stops another upload before accepting bytes');
    call_image_request_test_v1($ctx,'Agent, make this photo look like a watercolor painting',2);$revision=review_job_test_v1();$config=json_decode($revision['config_json'],true);
    call_image_check($config['reference']['asset_id']===$secondPhoto&&$config['call_image']['caller_reference']===true,'The exact caller photo is frozen into a normal revision job');
    $done=review_complete_test_v1($revision,static function($url,$body)use($pdo,$device):void{
        call_image_check(str_ends_with($url,'/images/edits'),'Caller photo revisions reuse the canonical editor');
        $pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=0,revision=revision+1 WHERE device_id=?')->execute([$device]);
    });
    call_image_check($done['status']==='failed','Revoking reference-photo access during provider IO prevents publication');
    echo "$checks call image collaboration checks passed.\n";
}finally{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(is_dir(STONEFELLOW_ROOT)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}
}
