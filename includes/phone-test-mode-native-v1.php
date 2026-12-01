<?php
declare(strict_types=1);
require_once __DIR__.'/phone-test-mode-v1.php';
require_once __DIR__.'/phone-browser-v1.php';
require_once __DIR__.'/phone-agent-workspace-v1.php';
require_once __DIR__.'/phone-information-exchange-v1.php';

function vp3_phone_test_recipient_v1(PDO $pdo,array $user,int $aid,string $device,int $now,bool $image,bool $request=true): array
{
    vp3_phone_information_id_v1($device);$d=vp3_phone_row_v1($pdo,(int)$user['id'],$device);
    vp3_phone_test_need_v1($d['device_status']==='approved'&&(int)$d['expires_at']>$now,'Choose a currently approved companion app.');
    $p=vp3_phone_communication_row_v1($pdo,$d);
    $e=vp3_phone_agent_workspace_ready_v1($pdo)?vp3_phone_agent_workspace_enrollment_v1($pdo,(int)$user['id'],$device):null;
    if($request)vp3_phone_test_need_v1(vp3_phone_information_allowed_v1($p),'Both owner and companion request permissions must be enabled.');
    if($image)vp3_phone_test_need_v1($e&&(int)$e['enabled']===1&&(int)$e['selected_agent_id']===$aid
        &&hash_equals($e['credential_hash'],$d['token_hash'])&&hash_equals($e['owner_fingerprint'],hash('sha256',$user['id'].':'.$user['password_hash']))
        &&vp3_phone_agent_device_marker_v1($pdo,$e),'Enable this Agent’s Inbox on the selected companion app.');
    return ['device_id'=>$device,'generation'=>(int)$d['generation'],'token_hash'=>$d['token_hash'],
        'profile_id'=>$p['profile_id'],'profile_revision'=>(int)$p['revision'],
        'grant_id'=>$image?$e['grant_id']:null,'grant_revision'=>$image?(int)$e['revision']:0];
}
function vp3_phone_test_current_v1(PDO $pdo,array $row,int $now): array
{
    $owner=(int)$row['owner_user_id'];$user=vp3_phone_test_user_v1($pdo,$owner);$c=json_decode($row['config_json'],true,32,JSON_THROW_ON_ERROR);
    vp3_phone_test_need_v1($c['mode']==='TEST MODE'&&in_array($row['state'],['running','finished'],true)&&(int)$row['expires_epoch']>$now
        &&hash_equals($c['owner_fingerprint'],hash('sha256',$owner.':'.$user['password_hash'])),'The TEST MODE grant changed.');
    $scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$c['agent_id'],'conversation_id'=>$c['conversation_id']]);
    $line=vp3_phone_workspace_number_v1($pdo,$scope,$c['number_id'],true);$phone=vp3_phone_test_owner_number_v1($pdo,$owner);
    vp3_phone_test_need_v1((int)$phone['phone_revision']===$c['phone_revision']&&$phone['phone_e164']!==''
        &&hash_equals($c['destination_hash'],hash('sha256',$phone['phone_e164']))
        &&hash_equals($c['line_hash'],hash('sha256',$line['phone_e164'].'|'.$line['provider_sid'])),'The saved admin number or assigned line changed.');
    return ['user'=>$user,'config'=>$c,'line'=>$line,'phone'=>$phone,'scope'=>$scope];
}
function vp3_phone_test_patch_v1(PDO $pdo,int $owner,string $id,array|callable $patch,?string $state=null): array
{
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$patch,$state):array{
        $pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo))->execute([$owner]);
        $row=vp3_phone_test_row_v1($pdo,$owner,$id,true);$r=json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR);
        $r=array_replace($r,is_callable($patch)?$patch($r):$patch);vp3_phone_test_save_v1($pdo,$row,$r,$state);return $r;
    });
}
function vp3_phone_test_claim_v1(PDO $pdo,array $row,string $step,int $now): bool
{
    $claimed=false;vp3_phone_test_patch_v1($pdo,(int)$row['owner_user_id'],$row['test_id'],static function(array $r)use($step,$now,&$claimed):array{
        if(($r[$step]??null)!=='waiting')return [];$claimed=true;return [$step=>'attempting',$step.'_attempt_epoch'=>$now];
    });return $claimed;
}
function vp3_phone_test_callback_url_v1(string $id,string $event): string
{
    return vp3_phone_browser_callback_v1('test_mode',['test'=>$id,'event'=>$event]);
}
/** Signed carrier events can only advance this exact one-shot call. */
function vp3_phone_test_callback_v1(PDO $pdo,string $id,string $event,array $form,string $signature,int $now): bool
{
    vp3_phone_test_need_v1(in_array($event,['answer','status'],true),'Invalid test callback.',422);
    $sid=vp3_phone_browser_verify_v1($form,$signature,vp3_phone_test_callback_url_v1($id,$event));
    $q=$pdo->prepare('SELECT owner_user_id FROM vp3_phone_test_runs_v1 WHERE test_id=?');$q->execute([$id]);$owner=(int)$q->fetchColumn();
    vp3_phone_test_need_v1($owner>0,'Test unavailable.',404);$speak=false;
    vp3_phone_test_patch_v1($pdo,$owner,$id,static function(array $r)use($pdo,$owner,$id,$event,$form,$sid,$now,&$speak):array{
        $live=vp3_phone_test_current_v1($pdo,vp3_phone_test_row_v1($pdo,$owner,$id),$now);
        vp3_phone_test_need_v1(in_array($r['call']??'', ['attempting','submitted','answered','completed','busy','failed','no-answer','canceled','uncertain'],true)
            &&(!isset($r['provider_sid'])||hash_equals($r['provider_sid'],$sid))
            &&($form['To']??'')===$live['phone']['phone_e164']&&($form['From']??'')===$live['line']['phone_e164'],'Test call binding changed.');
        if(in_array($r['call'],['completed','busy','failed','no-answer','canceled'],true))return [];
        if($event==='answer'){$speak=true;return ['call'=>'answered','provider_sid'=>$sid,'answered_epoch'=>$r['answered_epoch']??$now];}
        $state=$form['CallStatus']??'';
        if(!in_array($state,['completed','busy','failed','no-answer','canceled'],true))return [];
        $result=['call'=>$state,'provider_sid'=>$sid,'call_finished_epoch'=>$now];
        if(!empty($live['config']['conversation'])&&!in_array($r['conversation']??null,['failed','withheld','timed_out'],true))$result['conversation']='ended';
        return $result;
    });
    try{require_once __DIR__.'/phone-test-mode-chat-v1.php';vp3_phone_test_chat_publish_v1($pdo,$owner,$id,$now);}catch(Throwable){/* A Chat retry must not interrupt carrier audio. */}
    return $speak;
}
function vp3_phone_test_call_v1(PDO $pdo,array $row,array $live,int $now): array
{
    [$account]=vp3_phone_twilio_credentials_v100();
    $fields=['From'=>$live['line']['phone_e164'],'To'=>$live['phone']['phone_e164'],'Timeout'=>20,'TimeLimit'=>!empty($live['config']['conversation'])?180:60,
        'Url'=>vp3_phone_test_callback_url_v1($row['test_id'],'answer'),'Method'=>'POST',
        'StatusCallback'=>vp3_phone_test_callback_url_v1($row['test_id'],'status'),'StatusCallbackMethod'=>'POST'];
    // TEST MODE never enables recording, a browser SDK, or a production outreach policy.
    $response=vp3_phone_twilio_http_v100('POST','/2010-04-01/Accounts/'.$account.'/Calls.json',$fields);
    $sid=$response['sid']??null;vp3_phone_test_need_v1(is_string($sid)&&preg_match('/\ACA[a-f0-9]{32}\z/iD',$sid),'The carrier did not confirm this test call.');
    return ['provider_sid'=>$sid];
}
function vp3_phone_test_request_v1(PDO $pdo,array $row,array $live,int $now): array
{
    $c=$live['config'];$g=$c['recipient'];
    $current=vp3_phone_test_recipient_v1($pdo,$live['user'],$c['agent_id'],$g['device_id'],$now,false);
    foreach(['generation','token_hash','profile_id','profile_revision'] as $key)vp3_phone_test_need_v1($current[$key]===$g[$key],'The companion request grant changed.');
    vp3_phone_information_owner_v1($pdo,(int)$row['owner_user_id'],'information_create',[
        'device_id'=>$g['device_id'],'generation'=>$g['generation'],'profile_id'=>$g['profile_id'],'profile_revision'=>$g['profile_revision'],
        'exchange_id'=>$row['test_id'],'kind'=>'question','message'=>'TEST MODE: the server sent this request after your VP3 workspace tabs closed. Please reply to confirm you received it.']);
    return ['request'=>'sent','exchange_id'=>$row['test_id']];
}
function vp3_phone_test_model_v1(PDO $pdo,array $row,array $live,int $now): array
{
    require_once __DIR__.'/agent-initiative-v1.php';require_once __DIR__.'/agent-initiative-model-v1.php';
    $aid=$live['config']['agent_id'];$health=vp3_initiative_inference_health_v1($pdo,$live['user'],$aid);
    if(empty($health['ready']))return ['model'=>'blocked','model_route'=>$health['route']??'none','model_reason'=>$health['reason']??'route_unavailable'];
    $prompt=json_encode(['task'=>'Return one short sentence confirming a VP3 TEST MODE model-route check. Do not claim a call, request or image was delivered. No account records or tools are supplied.'],JSON_THROW_ON_ERROR);
    $answer=vp3_ai_with_budget_v1(20,static fn()=>vp3_initiative_model_v1($pdo,$live['user'],$prompt,'vp3.phone-test-mode.v1',$aid,true,
        beforeInference:static fn()=>vp3_phone_test_current_v1($pdo,vp3_phone_test_row_v1($pdo,(int)$row['owner_user_id'],$row['test_id']),time()),job:['background'=>true]));
    $value=vp3_tool_json_object_v1($answer,['message'],2000);$text=$value['message']??null;
    vp3_phone_test_need_v1(is_string($text)&&trim($text)!==''&&mb_strlen($text)<=240,'The model did not return a valid test result.');
    return ['model'=>'completed','model_route'=>$health['route'],'model_text'=>trim($text)];
}
/** Keep the single dedicated runner available for speech while this test call is active. */
function vp3_phone_test_image_can_claim_v1(array $row,int $now): bool
{
    $c=json_decode($row['config_json'],true);$r=json_decode($row['result_json'],true);
    return empty($c['conversation'])||!in_array($r['call']??null,['submitted','answered'],true)
        ||$now-(int)($r['call_submitted_epoch']??$row['created_epoch'])>=210;
}
function vp3_phone_test_image_queue_v1(PDO $pdo,array $row,array $live,int $now): array
{
    require_once __DIR__.'/agent-image-generation-v1.php';$c=$live['config'];$g=$c['recipient'];
    $current=vp3_phone_test_recipient_v1($pdo,$live['user'],$c['agent_id'],$g['device_id'],$now,true,$c['request']);
    vp3_phone_test_need_v1($current===$g,'The companion image grant changed.');
    $principal=['kind'=>$c['agent_id']>0?'user_agent':'system','owner_user_id'=>(int)$row['owner_user_id'],'agent_id'=>$c['agent_id']];
    $plan=['prompt'=>'A simple friendly blue orb floating over a warm Phoenix desert at sunset. Clean illustration, no text, one image.',
        'title'=>'VP3 TEST MODE image','size'=>'1024x1024','quality'=>'low','background'=>'opaque','count'=>1];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,?,'user',?,?)")
        ->execute([$c['conversation_id'],(int)$row['owner_user_id'],'TEST MODE: create the approved blue-orb test image for my companion app.',
            json_encode(['source'=>'phone_test_mode','test_id'=>$row['test_id']],JSON_THROW_ON_ERROR)]);
    $turn=(int)$pdo->lastInsertId();
    $result=vp3_image_queue_v1($pdo,$live['user'],$principal,$plan,['conversation_id'=>$c['conversation_id'],'chat_user_message_id'=>$turn]);
    $id=$result['id']??null;
    vp3_phone_test_need_v1(is_string($id),'The Image Specialist did not confirm its queued job.');
    return ['image'=>'queued','generation_id'=>$id];
}
function vp3_phone_test_image_reconcile_v1(PDO $pdo,array $row,array $live,int $now): array
{
    require_once __DIR__.'/agent-image-generation-v1.php';$r=json_decode($row['result_json'],true);$c=$live['config'];$g=$c['recipient'];
    $generation=vp3_image_row_v1($pdo,$live['user'],$r['generation_id']);$view=vp3_image_view_v1($pdo,$live['user'],$generation);
    if(in_array($view['status'],['queued','generating'],true))return [];
    if($view['status']!=='completed')return ['image'=>'failed','image_reason'=>$view['status']];
    vp3_phone_test_patch_v1($pdo,(int)$row['owner_user_id'],$row['test_id'],static fn(array $current):array=>[
        'image_generated_epoch'=>$current['image_generated_epoch']??$now,'image_saved_epoch'=>$current['image_saved_epoch']??$now]);
    $current=vp3_phone_test_recipient_v1($pdo,$live['user'],$c['agent_id'],$g['device_id'],$now,true,$c['request']);
    vp3_phone_test_need_v1($current===$g,'The companion image grant changed.');
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$row,$live,$c,$g,$r,$now):array{
        $owner=(int)$row['owner_user_id'];vp3_phone_account_v1($pdo,$owner,true);
        $fresh=vp3_phone_test_row_v1($pdo,$owner,$row['test_id'],true);
        vp3_phone_test_current_v1($pdo,$fresh,$now);
        $current=vp3_phone_test_recipient_v1($pdo,$live['user'],$c['agent_id'],$g['device_id'],$now,true,$c['request']);
        vp3_phone_test_need_v1($current===$g,'The companion image grant changed.');
        $source=vp3_phone_agent_workspace_source_v1($pdo,$live['user'],$c['agent_id'],'image',$r['generation_id'],$now);
        vp3_phone_test_need_v1($source!==null,'The saved test image is unavailable.');
        $item=vp3_phone_agent_workspace_store_v1($pdo,(int)$row['owner_user_id'],$c['agent_id'],$source,$now);
        $keys=[(int)$row['owner_user_id'],$g['device_id'],$g['grant_id'],$item['item_ref']];
        $q=$pdo->prepare('SELECT 1 FROM vp3_phone_agent_receipts_v1 WHERE owner_user_id=? AND device_id=? AND grant_id=? AND item_ref=?');$q->execute($keys);
        if(!$q->fetchColumn())$pdo->prepare('INSERT INTO vp3_phone_agent_receipts_v1(owner_user_id,device_id,grant_id,item_ref,source_revision,revision,updated_epoch) VALUES(?,?,?,?,?,1,?)')->execute([...$keys,$item['source_revision'],$now]);
        // The native Inbox receipt is delivery proof; notification states stay separate.
        require_once __DIR__.'/phone-test-mode-notifications-v1.php';
        $device=vp3_phone_row_v1($pdo,(int)$row['owner_user_id'],$g['device_id']);
        $notification=vp3_phone_test_image_notification_v1($pdo,$row,$device,$item,$now);
        return ['image'=>'inbox','item_ref'=>$item['item_ref'],'image_saved_epoch'=>$now,'image_sent_epoch'=>$now]+$notification;
    });
}
function vp3_phone_test_execute_v1(PDO $pdo,array $row,int $now,array $adapters=[]): void
{
    $owner=(int)$row['owner_user_id'];$id=$row['test_id'];$live=vp3_phone_test_current_v1($pdo,$row,$now);
    foreach(['call','request','image','model'] as $step){
        if(!vp3_phone_test_claim_v1($pdo,$row,$step,$now))continue;
        try{
            $fresh=vp3_phone_test_row_v1($pdo,$owner,$id);$live=vp3_phone_test_current_v1($pdo,$fresh,$now);
            $native=match($step){'call'=>'vp3_phone_test_call_v1','request'=>'vp3_phone_test_request_v1','image'=>'vp3_phone_test_image_queue_v1',default=>'vp3_phone_test_model_v1'};
            $result=($adapters[$step]??$native)($pdo,$fresh,$live,$now);
            if($step==='call')$result+=['call'=>'submitted','call_submitted_epoch'=>$now];
            vp3_phone_test_patch_v1($pdo,$owner,$id,static function(array $current)use($step,$result):array{
                if($step==='call'&&isset($current['provider_sid'],$result['provider_sid'])&&!hash_equals($current['provider_sid'],$result['provider_sid']))throw new RuntimeException('Carrier call binding changed.');
                if($step==='call'&&($current['call']??null)!=='attempting')unset($result['call']);return $result;
            });
        }catch(Throwable $error){vp3_phone_test_patch_v1($pdo,$owner,$id,[$step=>$step==='call'?'uncertain':'failed',
            $step.'_failure'=>['class'=>get_class($error),'file'=>basename($error->getFile()),'line'=>$error->getLine()],
            $step.'_reason'=>$step==='call'?'The carrier outcome was not confirmed. This test will not redial.':'The current step could not be completed. Check its saved permissions, route and quota.']);}
    }
    $fresh=vp3_phone_test_row_v1($pdo,$owner,$id);$r=json_decode($fresh['result_json'],true);
    if(($r['image']??null)==='queued'){
        try{$result=($adapters['image_reconcile']??'vp3_phone_test_image_reconcile_v1')($pdo,$fresh,vp3_phone_test_current_v1($pdo,$fresh,$now),$now);if($result)$r=vp3_phone_test_patch_v1($pdo,$owner,$id,$result);}
        catch(Throwable){$r=vp3_phone_test_patch_v1($pdo,$owner,$id,['image'=>'blocked','image_reason'=>'The saved image or companion permission changed.']);}
    }
    require_once __DIR__.'/phone-test-mode-chat-v1.php';
    vp3_phone_test_chat_publish_v1($pdo,$owner,$id,$now);
    if(!array_intersect(array_intersect_key($r,array_flip(['call','request','image','model'])),['waiting','attempting','queued']))
        vp3_phone_test_patch_v1($pdo,$owner,$id,[],'finished');
}
