<?php
declare(strict_types=1);
ini_set('session.use_cookies','0');ini_set('session.cache_limiter','');
require __DIR__.'/fixtures/coding-canvas-images-v1.php';
require_once dirname(__DIR__).'/includes/coding-canvas-phone-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-native-v1.php';
$checks=0;$calls=0;$owner=['id'=>1,'is_active'=>1];
function check(bool $yes,string $label): void{if(!$yes)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function denied(int $code,callable $fn,string $label): void{try{$fn();}catch(Throwable $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;check(true,$label);return;}throw new RuntimeException('Expected denial: '.$label);}
try{
    $pdo->exec("ALTER TABLE users ADD COLUMN password_hash VARCHAR(190) DEFAULT 'fixture'");
    $pdo->exec("ALTER TABLE users ADD COLUMN display_name VARCHAR(100) DEFAULT 'Fixture owner'");
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        // The shared image fixture uses minimal signed keys; Phone uses production unsigned Chat keys.
        $pdo->exec('ALTER TABLE chat_conversations MODIFY id BIGINT UNSIGNED NOT NULL');
        $pdo->exec('ALTER TABLE chat_messages MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
    }
    vp3_phone_schema_v1($pdo);vp3_phone_agent_workspace_install_v1($pdo);
    $app=canvas_images_fixture_app();$id=$app['canvas']['id'];$grant=canvas_images_fixture_settings($app,['phone_enabled'=>true,'edit_enabled'=>true,'automatic_triggers'=>['event']]);
    $earlier=vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$id,1,$grant['revision_token'],agent_event_uuid_v1920(),['prompt'=>'A reviewed cover from the earlier app']);
    $earlier=vp3_coding_canvas_images_view_v1($pdo,$owner,7,11,$id,1,$grant['revision_token'],$earlier['id'],true,static fn($url,$body,$key):array=>image_fixture_response_v1($body['size']));
    $app=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Revised phone image app',['html'=>'<h1>Phone image app</h1><div data-canvas-image-slot="cover"></div>','css'=>'','js'=>''],[],0,null,1);
    $app=vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,2,$app['state']['revision']);$app=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,2,1);
    $grant=canvas_images_fixture_settings($app,['phone_enabled'=>true,'edit_enabled'=>true,'automatic_triggers'=>['event']]);
    $catalog=vp3_coding_canvas_image_reuse_catalog_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    vp3_coding_canvas_image_reuse_save_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$catalog['revision_token'],[$earlier['id']]);
    $ownerOnly=canvas_images_fixture_app();$ownerGrant=canvas_images_fixture_settings($ownerOnly);
    $ownerJob=vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$ownerOnly['canvas']['id'],1,$ownerGrant['revision_token'],agent_event_uuid_v1920(),['prompt'=>'An independent owner cactus']);
    $deviceId=bin2hex(random_bytes(16));$token=vp3_phone_token_v1(random_bytes(32));$now=time();
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at)
        VALUES(?,1,?,'Canvas phone','guest','approved',1,'off',?,?,?)",[$deviceId,vp3_extension_hash_v2000($token),$now,$now+86400,$now]);
    if(!is_dir(STONEFELLOW_ROOT))mkdir(STONEFELLOW_ROOT,0700,true);session_save_path(STONEFELLOW_ROOT);session_id('canvas-image-phone-'.bin2hex(random_bytes(8)));session_start();
    $_SESSION=['user_id'=>1,'auth_password_fingerprint'=>hash('sha256','1:fixture'),'csrf_token'=>'fixture'];
    $delivery=vp3_coding_canvas_phone_v1($pdo,$owner,7,11,$id,2,'phone_send',[
        'dashboard'=>true,'device_id'=>$deviceId,'generation'=>1,'expected_revision'=>0,'request_id'=>agent_event_uuid_v1920(),'confirmed'=>true]);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    session_id('canvas-image-anonymous-'.bin2hex(random_bytes(8)));session_start();
    $_SESSION=['csrf_token'=>'fixture','phone_agent_workspace_key_v1'=>bin2hex(random_bytes(32))];session_write_close();
    session_start();$_COOKIE['vp3_phone_device_v1']=$token;
    $scope=vp3_phone_agent_workspace_scope_v1($pdo,null,$token,$deviceId);
    denied(404,fn()=>vp3_phone_agent_workspace_item_v1($pdo,$scope,$delivery['phone_delivery']['item_ref']),'Pending app requires holder approval');
    vp3_phone_dashboard_holder_v1($pdo,$token,['device_id'=>$deviceId,'operation'=>'installed','item'=>$delivery['phone_delivery']['item_ref'],'version'=>2]);
    vp3_phone_dashboard_owner_v1($pdo,$owner,'dashboard_budget',['device_id'=>$deviceId,'revision'=>0,'generation'=>1,'mode'=>'capped','daily'=>1000000,'monthly'=>2000000,'job'=>200000,'app'=>null,'service'=>null,'shared'=>null,'background'=>1000000,'threshold'=>80,'images'=>8,'confirmed'=>true,'request_id'=>agent_event_uuid_v1920()]);
    $resolved=vp3_phone_agent_workspace_item_v1($pdo,$scope,$delivery['phone_delivery']['item_ref']);
    $context=vp3_phone_agent_native_context_v1($pdo,null,['device_id'=>$deviceId,'item_ref'=>$resolved['item']['item_ref'],
        'scope_revision'=>$scope['scope_revision'],'source_revision'=>$resolved['item']['source_revision']]);
    session_write_close();
    check($scope['paired_access']===true&&!isset($_SESSION['user_id'],$_SESSION['auth_password_fingerprint']),'Real owner-approved paired Canvas opens without a user login');
    $input=['action'=>'image_generate','agent_id'=>7,'conversation_id'=>11,'canvas_id'=>$id,'revision'=>2,
        'expected_permission'=>$grant['revision_token'],'request_id'=>agent_event_uuid_v1920(),'options'=>['prompt'=>'A cactus requested on a phone',
            'automatic'=>['trigger'=>'event','key'=>'phone-scene-1']]];
    vp3_phone_agent_native_action_v1($pdo,$context,'canvas',$input);
    denied(403,fn()=>vp3_phone_agent_native_action_v1($pdo,$context,'canvas',array_replace($input,['action'=>'save_image_permissions'])),'A paired Canvas cannot change owner image permissions');
    foreach(['image_reuse_catalog','image_reuse_save','image_reuse_pixels'] as $action)denied(403,fn()=>vp3_phone_agent_native_action_v1($pdo,$context,'canvas',array_replace($input,['action'=>$action])),'The paired route rejects owner-only image continuity operations');
    denied(403,fn()=>vp3_phone_agent_native_action_v1($pdo,$context,'canvas',array_replace($input,['canvas_id'=>agent_event_uuid_v1920()])),'A paired item cannot substitute another Canvas');
    define('VP3_PHONE_AGENT_NATIVE_V1','canvas');$GLOBALS['VP3_PHONE_AGENT_NATIVE_EXECUTION_CONTEXT_V1']=['context'=>$context,'kind'=>'canvas'];
    $ownerRow=vp3_image_row_v1($pdo,$owner,$ownerJob['id']);
    vp3_coding_canvas_image_job_source_v1($pdo,$owner,$ownerRow,json_decode($ownerRow['config_json'],true));
    check(true,'An unrelated paired request does not revoke a valid owner-only queued app job');
    agent_job_cancel_v1900($pdo,$owner,(int)$ownerRow['run_id']);
    denied(403,fn()=>vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],agent_event_uuid_v1920(),
        ['prompt'=>'A timer cactus','automatic'=>['trigger'=>'timer','key'=>'phone-timer-1']]),'No-login phones cannot widen an event grant into automatic timers');
    $job=vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$input['request_id'],$input['options']);
    check($job['status']==='queued'&&$job['trigger']==='event'&&!isset($_SESSION['user_id']),'The canonical queue accepts explicitly permitted automatic no-login phone code');
    $row=vp3_image_row_v1($pdo,$owner,$job['id']);$q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=?');$q->execute([$job['id']]);$binding=$q->fetch();
    check($binding['actor_json']!==null&&!str_contains($binding['actor_json'],$token),'Durable phone attribution stores grant proof without the holder credential');
    // A different background session can validate the same saved paired authority.
    $savedSession=$_SESSION;$_SESSION=[];
    vp3_coding_canvas_image_job_source_v1($pdo,$owner,$row,json_decode($row['config_json'],true));
    check($_SESSION===[],'A worker revalidates paired authority without depending on or creating a phone login/session key');$_SESSION=$savedSession;
    $done=vp3_coding_canvas_images_view_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$job['id'],true,
        function($url,$body,$key)use(&$calls):array{$calls++;return image_fixture_response_v1($body['size']);});
    check($done['image_available']&&$calls===1&&!isset($_SESSION['user_id']),'A real paired phone receives one saved private result through the canonical Image Specialist');
    $reopened=vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],agent_event_uuid_v1920(),$input['options']);
    check($reopened['id']===$job['id']&&$calls===1,'Reopened connected-phone events reuse their exact saved automatic image without another charge');
    $editInput=array_replace($input,['action'=>'image_edit','request_id'=>agent_event_uuid_v1920(),
        'options'=>['source'=>$job['id'],'prompt'=>'Keep the cactus and change the pot','automatic'=>['trigger'=>'event','key'=>'phone-variant-1']]]);
    vp3_phone_agent_native_action_v1($pdo,$context,'canvas',$editInput);
    $variant=vp3_coding_canvas_images_edit_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$editInput['request_id'],$editInput['options']);
    $variant=vp3_coding_canvas_images_view_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$variant['id'],true,function($url,$body,$key)use(&$calls):array{
        check($url==='https://api.openai.com/v1/images/edits'&&count($body['images'])===1,'Phone edits send one approved private source through the fixed edit endpoint');
        $calls++;return image_fixture_response_v1($body['size']);
    });
    check($variant['image_available']&&$variant['source_id']===$job['id']&&!isset($_SESSION['user_id']),'An approved connected phone can edit its own saved app result without a user login');
    $same=vp3_coding_canvas_images_edit_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],agent_event_uuid_v1920(),$editInput['options']);
    check($same['id']===$variant['id']&&$calls===2,'A reopened automatic phone edit reuses its completed variant');
    $history=vp3_coding_canvas_images_list_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    check(in_array($earlier['id'],array_column($history,'id'),true)&&!isset($_SESSION['user_id']),'A no-login paired phone sees exactly the owner-approved earlier-version image');
    $pixels=vp3_coding_canvas_images_pixels_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$earlier['id']);
    check($pixels['id']===$earlier['id'],'The paired gallery can display an approved older image through current private authority');
    $carried=vp3_coding_canvas_images_edit_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],agent_event_uuid_v1920(),
        ['source'=>$earlier['id'],'prompt'=>'Create a phone variation of the reviewed earlier cover']);
    $carried=vp3_coding_canvas_images_view_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$carried['id'],true,function($url,$body,$key)use(&$calls):array{$calls++;return image_fixture_response_v1($body['size']);});
    check($carried['image_available']&&$carried['source_id']===$earlier['id']&&$calls===3&&!isset($_SESSION['user_id']),'A paired phone can edit the explicitly carried source without a main-user login');
    $areas=vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    foreach(['image_selections','image_selection_save','image_selection_pixels'] as $action)vp3_phone_agent_native_action_v1($pdo,$context,'canvas',array_replace($input,['action'=>$action]));
    $choice=vp3_coding_canvas_image_selection_save_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$areas['revision_token'],agent_event_uuid_v1920(),'cover','select',$earlier['id']);
    check($choice['areas'][0]['image_id']===$earlier['id']&&!isset($_SESSION['user_id']),'A real paired phone selects an approved earlier image without logging in or generating another image');
    $reopen=vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    check($reopen['areas'][0]['image_id']===$earlier['id'],'Reopening the paired app restores its exact durable image choice');
    check(vp3_coding_canvas_image_selection_pixels_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$reopen['revision_token'],'cover')['id']===$earlier['id'],'The native phone displays selected pixels through current paired authority');
    $beforeRevocation=$calls;
    // Run the actual owner ledger with overlapping phone holds. Two browser sessions may share the account.
    $device=vp3_phone_row_v1($pdo,1,$deviceId);
    $usage=vp3_phone_dashboard_usage_v1($pdo,1);
    $balance=vp3_phone_dashboard_balance_v1($usage,$device,vp3_phone_dashboard_control_v1($pdo,$device)['policy']);
    check($balance['used']===660&&$balance['held']===0,'Three real provider results become three attributed receipts without charging repeated requests');
    $accountSpent=array_sum(array_column($usage,'used'));
    $setPolicy=static function(array $d,array $values)use($pdo,$owner){
        $c=vp3_phone_dashboard_control_v1($pdo,$d);
        vp3_phone_dashboard_owner_v1($pdo,$owner,'dashboard_budget',$values+['device_id'=>$d['id'],'revision'=>$c['revision'],'account_revision'=>$c['account_revision'],
            'generation'=>(int)$d['generation'],'confirmed'=>true,'request_id'=>agent_event_uuid_v1920()]+$c['policy']);
    };
    $attempt=static fn(string $key,int $input=10,int $output=100)=>vp3_ai_service_usage_begin_v1($pdo,$owner,'image_generation','openai','gpt-image-1','system',$input,$output,
        ['attempt_key'=>$key,'job_key'=>$key,'required'=>true]);
    $setPolicy($device,['mode'=>'off']);
    denied(403,fn()=>$attempt('paused'),'Pause stops paid execution before dispatch');
    check(count(vp3_phone_dashboard_holder_v1($pdo,$token,['device_id'=>$deviceId])['home_apps'])===1,'Pausing AI leaves installed tools available');
    $setPolicy($device,['mode'=>'capped','shared'=>$accountSpent+150,'daily'=>800,'threshold'=>85,'background'=>0]);
    $first=$attempt('hold');
    check($first['phone_origin']&&$first['max_output_tokens']===100,'A main-account reservation carries the approved phone and app');
    denied(409,fn()=>$attempt('hold'),'A repeated provider attempt cannot reserve twice');
    $second=bin2hex(random_bytes(16));$otherHash=hash('sha256',random_bytes(32));$otherGrant=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at)
        VALUES(?,1,?,'Second phone','guest','approved',1,'off',?,?,?)",[$second,$otherHash,$now,$now+86400,$now]);
    $device2=vp3_phone_row_v1($pdo,1,$second);
    $enrollment=vp3_phone_agent_workspace_enrollment_v1($pdo,1,$deviceId);
    $enrollment['device_id']=$second;$enrollment['credential_hash']=$otherHash;$enrollment['grant_id']=$otherGrant;
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_agent_enrollments_v1('.implode(',',array_keys($enrollment)).') VALUES ('.implode(',',array_fill(0,count($enrollment),'?')).')',array_values($enrollment));
    $setPolicy($device2,['mode'=>'capped','daily'=>1000,'monthly'=>2000,'job'=>500,'images'=>3]);
    $bound=&$GLOBALS['VP3_PHONE_AGENT_NATIVE_EXECUTION_CONTEXT_V1']['context']['scope'];
    $original=$bound;$bound['device']=$device2;$bound['enrollment']=$enrollment;
    denied(402,fn()=>$attempt('second-while-held'),'A second phone sees the first hold and desktop use inside the account ceiling');
    $bound=$original;
    vp3_ai_service_usage_finish_v1($pdo,$first,[],'unknown',['provider_request_id'=>'late-1']);
    $balance=vp3_phone_dashboard_balance_v1(vp3_phone_dashboard_usage_v1($pdo,1),$device,vp3_phone_dashboard_control_v1($pdo,$device)['policy']);
    check($balance['held']===110&&$balance['used']===660,'Unknown outcomes retain the conservative hold');
    $receipt=['total_tokens'=>28];
    vp3_ai_service_usage_finish_v1($pdo,$first,$receipt,'completed',['provider_request_id'=>'wrong']);
    $before=count($GLOBALS['imageUsage']);
    for($i=0;$i<2;$i++)vp3_ai_service_usage_finish_v1($pdo,$first,$receipt,'completed',['provider_request_id'=>'late-1']);
    check(count($GLOBALS['imageUsage'])===$before+1,'An authenticated late receipt settles the package only once');
    check((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_events_v1 WHERE event_kind='AI usage'")->fetchColumn()===1,'Crossing a daily threshold creates one dated owner alert');
    $bound['device']=$device2;$bound['enrollment']=$enrollment;
    $nextHold=$attempt('second-after-release');
    check($nextHold['max_output_tokens']===100,'Unused reserved capacity is released for other phones');
    vp3_ai_service_usage_finish_v1($pdo,$nextHold,[],'aborted');
    $bound=$original;
    $setPolicy($device,['mode'=>'approval','daily'=>2000,'shared'=>null]);
    denied(403,fn()=>$attempt('ask'),'Approval mode requires a fresh owner decision');
    vp3_phone_dashboard_holder_v1($pdo,$token,['device_id'=>$deviceId,'operation'=>'ask','app'=>$id]);
    vp3_phone_dashboard_owner_v1($pdo,$owner,'dashboard_approve',['device_id'=>$deviceId,'generation'=>1,'app'=>$id,'confirmed'=>true,
        'request_id'=>agent_event_uuid_v1920(),'revision'=>vp3_phone_dashboard_control_v1($pdo,$device)['revision']]);
    $once=$attempt('once');vp3_ai_service_usage_finish_v1($pdo,$once,['total_tokens'=>5]);
    denied(403,fn()=>$attempt('again'),'One approval cannot authorize another attempt');
    $setPolicy($device,['mode'=>'capped','app'=>0]);
    denied(402,fn()=>$attempt('zero'),'A zero app sublimit is enforced');
    $setPolicy($device,['app'=>null,'background'=>1000000]);
    $next=vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],agent_event_uuid_v1920(),['prompt'=>'Another phone cactus']);
    $row=vp3_image_row_v1($pdo,$owner,$next['id']);$config=json_decode($row['config_json'],true);
    $pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=0,revision=revision+1 WHERE device_id=?')->execute([$deviceId]);
    denied(409,fn()=>vp3_coding_canvas_image_job_source_v1($pdo,$owner,$row,$config),'Revoking a phone after admission withdraws its durable image authority before dispatch');
    denied(403,fn()=>vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']),'A revoked phone cannot restore saved image selections');
    $pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=1,revision=revision-1 WHERE device_id=?')->execute([$deviceId]);
    $pdo->exec("UPDATE users SET password_hash='rotated' WHERE id=1");
    denied(409,fn()=>vp3_coding_canvas_image_job_source_v1($pdo,$owner,$row,$config),'Owner password rotation invalidates queued paired-phone image work');
    check($calls===$beforeRevocation,'Revoked phone work never makes a paid provider call');
    echo "Phone Canvas images: $checks checks passed (".$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).").\n";
}finally{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(is_dir(STONEFELLOW_ROOT)){$files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($files as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}
}
