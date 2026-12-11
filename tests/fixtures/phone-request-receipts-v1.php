<?php
declare(strict_types=1);

// Two independently paired responders deliberately use the same exchange id.
$sharedRef=bin2hex(random_bytes(16));
$results=[];
foreach (['Sam','Lee'] as $index=>$name) {
    $phone=ppd_make($pdo,1,$name);
    $phoneRow=ppd_row($pdo,$phone);
    $pid=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(?,?,?,1,1,1,?)',[1,$phoneRow['id'],$pid,$now]);
    $bound=['device_id'=>$phoneRow['id'],'generation'=>(int)$phoneRow['generation'],'profile_id'=>$pid,'profile_revision'=>1,'exchange_id'=>$sharedRef];
    $type=$index===0?'file_request':'question';
    vp3_phone_information_owner_v1($pdo,1,'information_create',$bound+['kind'=>$type,'message'=>$index===0?'Fridge serial number':'Which door?']);
    vp3_phone_device_v1($pdo,$phone['token'],'information_accept',$bound+['version'=>1]);
    if ($index===0) {
        $upload=$bound+['version'=>2,'share_confirmed'=>true,'file_base64'=>base64_encode('Serial number 123')];
        vp3_phone_device_v1($pdo,$phone['token'],'information_attach_file',$upload);
        vp3_phone_device_v1($pdo,$phone['token'],'information_attach_file',$upload);
    } else vp3_phone_device_v1($pdo,$phone['token'],'information_reply',$bound+['version'=>2,'response'=>'West door']);
    $results[]=vp3_phone_sql_v1($pdo,'SELECT n.notice_ref,o.event_ref FROM vp3_phone_owner_notices_v1 n JOIN vp3_phone_push_outbox_v1 o ON o.source_id=n.notice_ref AND o.device_id=?
        WHERE n.device_id=? AND n.source_ref IN (?,?) ORDER BY n.id',[$rd['id'],$phoneRow['id'],$sharedRef.':2',$sharedRef.':3'])->fetchAll();
    ppd_check(count($results[$index])===2,'acceptance and submission have distinct stable alerts for '.$name);
}
vp3_phone_push_delivery_run_v1($pdo,25,'vp3_phone_push_source_current_v1',$send,time(),$key);
$openOwner=fn(array $n)=>vp3_phone_notification_owner_v1($pdo,1,'push_notice',['notice_ref'=>$n['notice_ref']],time(),$key)['response_receipt'];
$accepted=$openOwner($results[0][0]);$fileReceipt=$openOwner($results[0][1]);$reply=$openOwner($results[1][1]);
ppd_check($accepted['phone']==='Sam' && $accepted['state']==='accepted' && !$accepted['attachment'] && $accepted['answer']==='','old acceptance stays exact after file upload');
ppd_check($fileReceipt['request']==='Fridge serial number' && $fileReceipt['description']==='submitted a text file' && $fileReceipt['phone']==='Sam','file response identifies the submitting phone, content type and original request');
ppd_check($reply['phone']==='Lee' && $reply['request']==='Which door?' && $reply['answer']==='West door','second phone with same exchange id opens its own question and answer');
$holderRead=fn(string $action,array $n)=>vp3_phone_device_v1($pdo,$receiver['token'],$action,['device_id'=>$rd['id'],'event_ref'=>$n['event_ref']]);
ppd_check($holderRead('push_owner_response',$results[0][1])['owner_page']===true,'session-only enrollment uses the authenticated owner route');
vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_agent_device_grants_v1(owner_user_id,device_id,grant_id,approved_epoch) VALUES(?,?,?,?)',[1,$rd['id'],$grant,$now]);
ppd_check($holderRead('push_resolve',$results[0][1])['target']===['tab'=>'owner','notice_ref'=>$results[0][1]['notice_ref']],'tap resolves the exact owner notice');
ppd_check($holderRead('push_owner_response',$results[0][1])['response_receipt']['request']==='Fridge serial number','owner-designated phone can open its exact receipt while signed out');
ppd_check($holderRead('push_owner_response_file',$results[0][1])['information']['download']['base64']===base64_encode('Serial number 123'),'only the exact submitted bytes download');
ppd_reject(404,fn()=>$holderRead('push_owner_response_file',$results[0][0]),'an acceptance cannot download the later file');
ppd_reject(404,fn()=>vp3_phone_device_v1($pdo,$phone['token'],'push_owner_response',['device_id'=>$phoneRow['id'],'event_ref'=>$results[0][1]['event_ref']]),'other paired phone cannot retrieve this receipt');
$setMode=fn($from,$to)=>vp3_phone_device_v1($pdo,$receiver['token'],'push_lock_screen',['device_id'=>$rd['id'],'expected_mode'=>$from,'mode'=>$to]);
$getPreview=fn($n)=>vp3_phone_device_v1($pdo,$receiver['token'],'push_preview',['event_ref'=>$n['event_ref']]);
$setMode('preview','action');
$brief=$getPreview($results[0][1])['activity_preview']['body'];
ppd_check(str_contains($brief,'Sam submitted a text file') && str_contains($brief,substr($sharedRef,0,8)) && !str_contains($brief,'Fridge'),'action-only identifies submission and request without exposing its contents');
$setMode('action','preview');
ppd_check(str_contains($getPreview($results[0][1])['activity_preview']['body'],'Fridge serial number'),'preview names the original request');
$detail=$getPreview($results[1][1])['activity_preview']['body'];
ppd_check(str_contains($detail,'Lee') && str_contains($detail,'Which door?') && str_contains($detail,'West door'),'preview includes named responder, request and answer');
$setMode('preview','private');
ppd_check(!isset($getPreview($results[0][1])['activity_preview']),'private lock screen omits response details');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=0 WHERE device_id=?',[$fileReceipt['device_id']]);
ppd_reject(404,fn()=>$holderRead('push_owner_response_file',$results[0][1]),'withdrawing sender permission blocks the old attachment');
ppd_reject(404,fn()=>$openOwner($results[0][1]),'withdrawn request no longer opens on desktop');
