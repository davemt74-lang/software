<?php
declare(strict_types=1);
require __DIR__.'/fixtures/call-images-v1.php';
require_once dirname(__DIR__).'/includes/coding-canvas-jobs-v1.php';
$checks=0;$images=0;$apps=0;
function visual_settings_v1(array $ctx,array $extra=[]):void{call_image_settings_test_v1($ctx,['enabled'=>true,'send_to_phone'=>true,'reference_enabled'=>false,'visual_suggestions'=>true,'apps_enabled'=>true,'app_phone_enabled'=>true,'expected_revision'=>0]+$extra);}
function visual_decision_v1(array $ctx,string $caption,int $seq,callable $model):array{
    $at=time()+8*$seq;$chunk=vp3_operator_live_chunk_v1(db(),$ctx['scope'],$ctx['public'],$ctx['token'],$seq,str_repeat("\0",128000),$at,static fn()=>$caption,static fn()=>$at,str_repeat("\0",128000));
    return vp3_operator_participation_decide_v1(db(),$ctx['scope'],$ctx['public'],$ctx['token'],$ctx['participation'],$chunk['receipts'],[],$at,$model,static fn()=>$at);
}
function visual_complete_app_v1(array $ctx,?callable $during=null):array{
    $pdo=db();$r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE call_id=?',[$ctx['id']])->fetch();
    $claim=agent_job_claim_run_v1900($pdo,$ctx['owner'],(int)$r['run_id'],'cloud',agent_worker_cloud_worker_id_v1910(1),180);
    $result=vp3_coding_canvas_execute_v1($pdo,$ctx['owner'],$claim,static function($pdo,$user,$model,$run,$request,$prompt,$previous,$diagnostic,$context)use($during):array{
        call_image_check($previous===null&&$context['before_dispatch'](),'The call app dispatch uses the canonical source and lease checks');
        $GLOBALS['apps']++;if($during)$during($pdo);
        return ['title'=>'Mountain planning app','artifact'=>['html'=>'<h1>Mountain planning app</h1><button id="add">Add stop</button><p id="count">0 stops</p>','css'=>'button{min-height:44px}','js'=>'let count=0;document.getElementById("add").onclick=()=>document.getElementById("count").textContent=++count+" stops";']];
    });return [$r,$result];
}
try{
    extract(call_image_setup_v1());
    if(!is_dir(STONEFELLOW_ROOT))mkdir(STONEFELLOW_ROOT,0700,true);session_save_path(STONEFELLOW_ROOT);session_id('call-visuals-'.bin2hex(random_bytes(8)));session_start();$_SESSION=['csrf_token'=>'fixture','phone_agent_workspace_key_v1'=>bin2hex(random_bytes(32))];$_COOKIE['vp3_phone_device_v1']=$token;
    $model=['provider'=>'openai','model'=>'gpt-coding-call-fixture'];vp3_ai_service_save_model_v1($pdo,$model['provider'],$model['model'],$model['model'],['code_build','code_repair']);vp3_coding_canvas_model_save_v1($pdo,$owner,$model);
    foreach(['yes','Agent, yes','build an app for trip planning','Agent, maybe later build an app for trip planning','Agent, build an app for https://example.com'] as $text)call_image_check(vp3_call_visual_plan_v1($text)===null,'Ambiguous discussion cannot admit image or app work: '.$text);
    $off=call_image_fixture_v1();call_image_settings_test_v1($off,['enabled'=>true,'send_to_phone'=>true,'expected_revision'=>0]);$settings=call_image_settings_test_v1($off);
    call_image_check(!$settings['visual_suggestions']&&!$settings['apps_enabled']&&!$settings['app_phone_enabled'],'Visual proposals, app creation and app sharing start off independently');
    call_image_check(vp3_call_visual_context_v1($pdo,$owner,$off['id'],time())===null,'The conversation model gets no visual proposal authority by default');
    call_image_deny(403,fn()=>call_image_request_test_v1($off,'Agent, build an app for a mountain trip'),'An addressed app request still needs the separate app grant');
    $ctx=call_image_fixture_v1();visual_settings_v1($ctx);
    $proposed=visual_decision_v1($ctx,'Agent, what do you think of a mountain sketch?',1,static function($user,$evidence,$guard):string{
        call_image_check(isset($evidence['optional_visual']['grant_id']),'The bounded conversation decision receives only the explicit current visual grant');$guard();return json_encode(['action'=>'suggest_image','title'=>'a mountain route','prompt'=>'A mountain route with three scenic stops']);
    });
    call_image_check($proposed['state']==='speak'&&str_contains($proposed['text'],'create that suggested image')&&(int)$pdo->query('SELECT COUNT(*) FROM agent_image_generations_v1')->fetchColumn()===0,'An optional suggestion asks for exact acceptance before image work');
    $g=vp3_call_image_grant_v1($pdo,$ctx['id']);$assist=vp3_operator_live_assist_row_v1($pdo,$ctx['id']);$part=vp3_operator_participation_row_v1($pdo,$ctx['id']);
    call_image_check(hash_equals(vp3_operator_participation_proof_v1($assist,$ctx['public'],1,$proposed['text'],$part['token_hash']),$proposed['proof']),'The visual question carries the same protected conversational speech proof');
    call_image_check(vp3_call_visual_context_v1($pdo,$owner,$ctx['id'],time())===null,'Only one optional proposal can be offered during a call');
    call_image_request_test_v1($ctx,'Agent, create that suggested image',2);$image=$pdo->query('SELECT * FROM agent_image_generations_v1 ORDER BY run_id DESC LIMIT 1')->fetch();
    $config=json_decode($image['config_json'],true);call_image_check($config['prompt']==='A mountain route with three scenic stops','Exact addressed acceptance freezes the proposed prompt in the existing image queue');
    vp3_image_tick_v1($pdo,$owner,$image,static function($url,$body):array{$GLOBALS['images']++;return image_fixture_response_v1($body['size']);});
    call_image_check($images===1&&$pdo->query("SELECT state FROM vp3_call_visual_proposals_v1 WHERE call_id=".$ctx['id'])->fetchColumn()==='accepted','One accepted proposal produces one ordinary call image');
    call_image_deny(409,fn()=>call_image_request_test_v1($ctx,'Agent, create that suggested image',3),'A later repeat cannot create a second image from the settled suggestion');
    $decline=call_image_fixture_v1();visual_settings_v1($decline);
    visual_decision_v1($decline,'Agent, could a sketch help?',1,static fn()=>json_encode(['action'=>'suggest_image','title'=>'a desert sunset','prompt'=>'A desert sunset sketch']));
    $answer=call_image_request_test_v1($decline,'Agent, skip that suggested image',2);call_image_check($answer['state']==='speak'&&str_contains($answer['text'],'No image request')&&$images===1,'Declining a visual proposal does not spend an image request');
    $expired=call_image_fixture_v1();visual_settings_v1($expired);
    visual_decision_v1($expired,'Agent, would an illustration help?',1,static fn()=>json_encode(['action'=>'suggest_image','title'=>'a mountain ridge','prompt'=>'A mountain ridge illustration']));
    $pdo->prepare('UPDATE vp3_call_visual_proposals_v1 SET expires_epoch=? WHERE call_id=?')->execute([time()-1,$expired['id']]);call_image_deny(409,fn()=>call_image_request_test_v1($expired,'Agent, create that suggested image',2),'An expired visual proposal cannot authorize new paid work');
    $appCall=call_image_fixture_v1();visual_settings_v1($appCall);$queued=call_image_request_test_v1($appCall,'Agent, build an app for planning mountain stops');
    $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE call_id=?',[$appCall['id']])->fetch();$run=vp3_coding_canvas_job_row_v1($pdo,$owner,(int)$r['run_id']);$goal=json_decode($run['goal'],true);
    call_image_check($queued['app_queued']&&$run['source_kind']==='coding_canvas'&&$goal['call_origin']['grant_id']===vp3_call_image_grant_v1($pdo,$appCall['id'])['grant_id']&&$goal['commands']===[],'An addressed app request queues one canonical private Coding job without command grants');
    $same=vp3_call_app_queue_v1($pdo,$owner,vp3_call_image_grant_v1($pdo,$appCall['id']),'planning mountain stops',1);call_image_check($same['run_id']===(int)$r['run_id'],'Lost app admission responses recover the same run');
    call_image_deny(429,fn()=>vp3_call_app_queue_v1($pdo,$owner,vp3_call_image_grant_v1($pdo,$appCall['id']),'Another app',2),'The per-call app cap cannot be reset by a new request');
    [$r,$result]=visual_complete_app_v1($appCall);call_image_check($result['ok']&&$apps===1,'The existing Coding worker saves one call app draft');
    $canvas=vp3_coding_canvas_read_v1($pdo,$owner,7,$r['canvas_id']);call_image_check($canvas['canvas']['active_revision']===null&&!$canvas['revision']['test_passed'],'Generated app code stays an untested private draft');
    call_image_check(!vp3_call_app_phone_allowed_v1($pdo,$owner,$r['canvas_id'],$d,vp3_phone_agent_workspace_enrollment_v1($pdo,1,$device),time()),'Automatic canvas discovery cannot expose an undelivered call app');
    $notice=vp3_call_image_notice_v1($pdo,$appCall['scope'],$appCall['public'],$appCall['token'],$appCall['participation'],time());
    call_image_check($notice['based_on_seq']===-100&&str_contains($notice['text'],'sent the private app draft preview'),'The live notice confirms the actual approved phone Inbox delivery');
    $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE call_id=?',[$appCall['id']])->fetch();$scope=vp3_phone_agent_workspace_scope_v1($pdo,null,$token,$device);$item=vp3_phone_agent_workspace_item_v1($pdo,$scope,$r['item_ref']);
    call_image_check($item['source']['target']['canvas_id']===$r['canvas_id']&&$item['source']['target']['revision']===1,'The approved phone resolves the exact private draft through the existing sandbox source');
    call_image_check(!vp3_call_app_phone_allowed_v1($pdo,$owner,$r['canvas_id'],array_replace($d,['id'=>str_repeat('b',32)]),$scope['enrollment'],time()),'Another paired phone cannot inherit the call app preview');
    $turn=vp3_operator_voice_prepare_v1($pdo,$appCall['scope'],$appCall['public'],$appCall['token'],-100,$notice['text'],$notice['proof'],false,time(),static fn()=>str_repeat("\0",3200),null,$appCall['participation']);
    vp3_operator_voice_claim_v1($pdo,$appCall['scope'],$appCall['public'],$appCall['token'],-100,$turn['turn_token'],time(),$appCall['participation']);
    call_image_check((int)vp3_call_image_sql_v1($pdo,'SELECT notice_claimed FROM vp3_call_app_requests_v1 WHERE call_id=?',[$appCall['id']])->fetchColumn()===1,'Only the actual protected speech claim consumes the app delivery announcement');
    vp3_operator_voice_finish_v1($pdo,$appCall['scope'],$appCall['public'],$appCall['token'],-100,$turn['turn_token'],time(),$appCall['participation']);
    call_image_check(vp3_call_image_notice_v1($pdo,$appCall['scope'],$appCall['public'],$appCall['token'],$appCall['participation'],time())['state']==='wait','A delivered app notice cannot be spoken a second time');
    require_once dirname(__DIR__).'/includes/coding-canvas-phone-v1.php';
    $other=$d;$other['id']=bin2hex(random_bytes(16));$other['token_hash']=hash('sha256',bin2hex(random_bytes(32)));$other['device_name']='Explicitly chosen phone';
    $columns=array_keys($other);$pdo->prepare('INSERT INTO vp3_phone_devices_v1('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')')->execute(array_values($other));
    $_SESSION['user_id']=1;$_SESSION['auth_password_fingerprint']=hash('sha256','1:'.$owner['password_hash']);
    $manual=vp3_coding_canvas_phone_v1($pdo,$owner,7,11,$r['canvas_id'],1,'phone_send',['confirmed'=>true,'device_id'=>$other['id'],'generation'=>1,'expected_revision'=>0,'request_id'=>agent_event_uuid_v1920()]);
    unset($_SESSION['user_id'],$_SESSION['auth_password_fingerprint']);
    $otherEnrollment=vp3_phone_agent_workspace_enrollment_v1($pdo,1,$other['id']);
    call_image_check($manual['phone_delivery']['device_id']===$other['id']&&vp3_call_app_phone_allowed_v1($pdo,$owner,$r['canvas_id'],$other,$otherEnrollment,time()),'An explicit owner Canvas send can separately authorize another phone without inheriting the call grant');
    $revoke=call_image_fixture_v1();visual_settings_v1($revoke);call_image_request_test_v1($revoke,'Agent, build an app for a private packing list');
    [$revoked,$result]=visual_complete_app_v1($revoke,static function(PDO $pdo)use($revoke):void{$pdo->prepare('UPDATE vp3_call_image_grants_v1 SET apps_enabled=0 WHERE call_id=?')->execute([$revoke['id']]);});
    call_image_check(!$result['ok']&&(int)vp3_call_image_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_coding_canvases_v1 WHERE id=?',[$revoked['canvas_id']])->fetchColumn()===0,'Revoking app permission during generation prevents private draft publication and phone delivery');
    $failedView=vp3_coding_canvas_job_view_v1($pdo,vp3_coding_canvas_job_row_v1($pdo,$owner,(int)$revoked['run_id']));call_image_check(!$failedView['can_retry'],'A call app failure does not offer a second paid call attempt');
    call_image_deny(409,fn()=>vp3_coding_canvas_retry_v1($pdo,$owner,7,11,(int)$revoked['run_id'],agent_event_uuid_v1920()),'The generic Coding retry cannot bypass the per-call app cap or detach its source grant');
    $before=call_image_fixture_v1();visual_settings_v1($before);call_image_request_test_v1($before,'Agent, build an app for a recipe checklist');$pdo->prepare('UPDATE vp3_call_image_grants_v1 SET apps_enabled=0 WHERE call_id=?')->execute([$before['id']]);$n=$apps;[$row,$result]=visual_complete_app_v1($before);call_image_check(!$result['ok']&&$apps===$n,'Revocation before dispatch stops the Coding provider entirely');
    $tamper=call_image_fixture_v1();visual_settings_v1($tamper);call_image_request_test_v1($tamper,'Agent, build an app for a scenic itinerary');$changed=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE call_id=?',[$tamper['id']])->fetch();$job=vp3_coding_canvas_job_row_v1($pdo,$owner,(int)$changed['run_id']);$goal=json_decode($job['goal'],true);$goal['prompt']='Different unapproved work';$pdo->prepare('UPDATE agent_workflow_runs SET goal=? WHERE id=?')->execute([json_encode($goal),$changed['run_id']]);$n=$apps;[$row,$result]=visual_complete_app_v1($tamper);call_image_check(!$result['ok']&&$apps===$n,'The exact call prompt proof is checked again before provider dispatch');
    $pdo->exec('DROP TABLE vp3_call_app_requests_v1');call_image_check(!vp3_call_app_phone_allowed_v1($pdo,$owner,$r['canvas_id'],$d,$scope['enrollment'],time()),'Missing call delivery metadata cannot expose call-created code as an ordinary Canvas');
    $message=vp3_call_image_sql_v1($pdo,'SELECT id,context_json FROM chat_messages WHERE conversation_id=11 ORDER BY id DESC')->fetchAll();$message=array_values(array_filter($message,static fn(array $m):bool=>(json_decode($m['context_json']??'{}',true)['coding_canvas_run_id']??null)===(int)$r['run_id']))[0];
    call_image_check(!vp3_call_image_phone_allowed_v1($pdo,$owner,'agent_result',(string)$message['id'],$d,$scope['enrollment'],time()),'A Chat announcement cannot bypass missing call app delivery metadata');
    call_image_check($images===1,'App builds and all visual proposal controls make no extra image-provider calls');
    echo "$checks call visual and app checks passed.\n";
}finally{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(is_dir(STONEFELLOW_ROOT)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}
}
