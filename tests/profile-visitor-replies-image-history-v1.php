<?php
declare(strict_types=1);

define('VP3_PROFILE_VISITOR_REPLIES_HELPERS_ONLY',true);
require __DIR__.'/fixtures/profile-image-owner-notice-v1.php';
require __DIR__.'/fixtures/profile-visitor-replies-v1.php';

// Real SQL, image admission, return redemption and workflow publication. Only
// email and image-provider transports are injected local spies.
$imageHistoryChecks=0;
function vri_check(bool $ok,string $label):void
{if(!$ok)throw new RuntimeException($label);++$GLOBALS['imageHistoryChecks'];echo 'PASS '.$label.PHP_EOL;}
function vri_window():array
{
    $now=(int)floor(microtime(true)*1000);return ['from_utc_ms'=>$now-60000,'to_utc_ms'=>$now+60000,
        'previous'=>['from_utc_ms'=>$now-120000,'to_utc_ms'=>$now-60000]];
}
function vri_analytics(int $owner=1):array
{
    $own=!db()->inTransaction();if($own)db()->beginTransaction();
    try{return vp3_profile_image_analytics_v1(db(),$owner,vri_window(),vp3_profile_analytics_native_history_v1(db(),$owner));}
    finally{if($own&&db()->inTransaction())db()->rollBack();}
}
function vri_public_denied(array $case):bool
{
    $ctx=vr_resume($case,'c');
    try{vp3_profile_agent_public_bound_conversation_v1(db(),$ctx,$case['cid']);return false;}
    catch(VP3ProfileAgentPublicException $error){return $error->httpStatus===404;}
}
function vri_notice_file_denied(int $owner,int $cid,string $request):bool
{
    try{vp3_profile_image_owner_notice_file_v1(db(),$owner,$cid,$request,'result');return false;}
    catch(VP3ProfileAgentPublicException $error){return $error->httpStatus===404;}
}
function vri_notice_source_denied(int $owner,int $cid,string $request):bool
{
    try{return vp3_profile_image_owner_notice_source_v1(db(),$owner,$request,$cid)===null;}
    catch(VP3ProfileAgentPublicException $error){return $error->httpStatus===404;}
}
function vri_admit(array $ctx,int $cid,int $base,string $request):array
{
    $pdo=db();$observer=$pdo->afterSql;$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
    $pdo->afterSql=static function(string $sql,PA3PDO $connection)use($observer):void{
        $GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);if($observer)$observer($sql,$connection);
    };
    try{return vp3_profile_agent_public_message_service_v110($pdo,$ctx,'Use the second style on my saved image.',$cid,
        ['async'=>true,'chat_mode'=>'agent','client_request_id'=>$request,
            'image_edit'=>edit_intent($base>0?['base_message_id'=>$base,'image_id'=>12]:[])]);}
    finally{$pdo->afterSql=$observer;}
}

try{
    image_notice_setup_v1();vr_fixture_schema(db());
    $GLOBALS['vrConfig']=['send_profile_reply_email'=>true,'email'=>'fixture-sender@example.test','base_url'=>'https://profile.example.test'];
    $GLOBALS['vrMail']=[];$pdo=db();
    $originalReceipt=vri_admit(vr_context(0),0,0,bin2hex(random_bytes(16)));
    edit_dispatch($originalReceipt);$first=edit_row($originalReceipt);$cid=(int)$first['conversation_id'];
    vri_check($first['state']==='completed'&&count($GLOBALS['editProviderCalls'])===1,'original image has one actual canonical completion through the injected transport');
    $case=['cid'=>$cid,'visitor'=>0,'browser'=>'b','turn_id'=>(int)$first['turn_id'],'visitor_message_id'=>(int)$first['visitor_message_id']];
    $boundSource=vp3_profile_visitor_replies_source_v1($pdo,1,$cid);$binding=$boundSource['binding'];
    vr_subscribe($case,'email');vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
    $fresh=vr_context(0,'c');vp3_profile_visitor_replies_redeem_v1($pdo,$fresh,vr_token($GLOBALS['vrMail'][0]['body']));
    $ctx=vr_resume($case,'c');$grantId=$ctx['visitor_return_grant']['grant_id'];
    vri_check($ctx['conversation_authority']['credential_hash']!==$binding['credential_hash']
        &&(int)vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$cid)['id']===$cid,
        'verified return opens the exact image conversation under its own browser credential');

    // Real visitor rate spacing; do not age saved source rows to bypass it.
    usleep(2100000);$request=bin2hex(random_bytes(16));
    $receipt=vri_admit($ctx,$cid,(int)$first['result_message_id'],$request);
    $row=edit_row($receipt);$turn=vp3_profile_handoff_row_pa3($pdo,(int)$row['turn_id']);
    $accepted=json_decode($turn['accepted_json'],true,16,JSON_THROW_ON_ERROR);
    vri_check($row['state']==='queued'&&(int)$row['conversation_id']===$cid
        &&(int)$row['base_message_id']===(int)$first['result_message_id']
        &&$turn['credential_hash']===$ctx['conversation_authority']['credential_hash']
        &&$accepted['visitor_return']['grant_id']===$grantId,
        'returned image revision preserves the original subject and freezes its exact new admission grant');
    // The mutable response token fences each new inference; source identity
    // includes the binding message, owner, Agent, visitor, session and browser.
    vri_check(vp3_profile_visitor_replies_source_v1($pdo,1,$cid)['binding_hash']===$boundSource['binding_hash'],
        'returned image admission never rewrites the immutable original conversation binding');
    pa3_login(4);$_COOKIE=[];$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
    $result=edit_dispatch($receipt);$row=edit_row($receipt);
    vri_check(($result['reason']??null)==='completed'&&$row['state']==='completed'
        &&count($GLOBALS['editProviderCalls'])===2,
        'returned image worker publishes exactly once without visitor cookies or an owner session');
    $body=$GLOBALS['editProviderCalls'][1][1];
    vri_check(count($body['images'])===2&&$body['images'][0]['image_url']==='data:image/png;base64,'.base64_encode(edit_png(1024,127)),
        'returned revision sends only its saved parent pixels and selected approved reference');
    edit_dispatch($receipt);
    vri_check(count($GLOBALS['editProviderCalls'])===2&&pa3_count('profile_image_edits_v1',"state='completed'")===2,
        'completed returned-image retry cannot create another paid attempt or completion');

    $ctx=vr_resume($case,'c');$state=vp3_profile_agent_public_state_service_v110($pdo,$ctx,$cid);
    $public=vp3_profile_image_edit_public_projection_v1($pdo,$ctx,$cid,$state);$messages=array_column($public['messages'],null,'id');
    vri_check(isset($messages[(int)$first['result_message_id']]['image_edit'],$messages[(int)$row['result_message_id']]['image_edit'])
        &&$messages[(int)$row['result_message_id']]['image_edit']['source_credit']['references']===[['title'=>'Style 12']],
        'returned history keeps both original and revised images with exact frozen selected credit');
    vri_check(vp3_profile_image_edit_file_v1($pdo,1,$cid,(int)$row['result_message_id'])['bytes']===edit_png(1024,127),
        'verified returned conversation resolves the exact published revised pixels');
    pa3_login(1);$_COOKIE=[];$source=vp3_profile_image_owner_notice_source_v1($pdo,1,$row['request_id'],$cid);
    $notice=vp3_profile_image_owner_notice_v1($pdo,1,$cid,$row['request_id']);
    vri_check($source!==null&&$notice!==null&&$notice['result']['available']&&$notice['is_revision']
        &&array_column($notice['references'],'asset_id')===[12],
        'owner completion notice proves returned image lineage and exact selected reference');
    vri_check(pa3_count('notifications',"type='profile_image_completed'")===2&&$notice['delivery_needed']&&!$notice['read'],
        'returned completion creates one unread owner notice without inventing viewed evidence');
    $history=vp3_profile_image_edit_owner_history_v1($pdo,pa3_owner());
    vri_check($history['total_completed']===2&&count($history['records'])===2,
        'owner image history keeps both canonical completed uses');
    $analytics=vri_analytics();
    vri_check($analytics['coverage']==='ready'&&$analytics['points']['image_creations_completed']['current']['value']===2
        &&$analytics['points']['image_revisions_completed']['current']['value']===1
        &&$analytics['points']['image_creations_completed']['current']['coverage']==='complete',
        'image report counts returned completion and revision with complete source coverage');
    vri_check(vp3_profile_image_owner_notice_file_v1($pdo,1,$cid,$row['request_id'],'result')['bytes']===edit_png(1024,127)
        &&vp3_profile_image_owner_notice_file_v1($pdo,1,$cid,$row['request_id'],'reference',12)['bytes']===edit_png(2,12),
        'owner notice serves exact saved result and approved reference pixels');
    vri_check(vri_notice_source_denied(4,$cid,$row['request_id'])
        &&vri_notice_file_denied(4,$cid,$row['request_id'])
        &&vri_analytics(4)['points']['image_creations_completed']['current']['value']===0,
        'returned-image proof cannot transfer source, pixels or report count to another owner');
    vri_check(vri_notice_file_denied(1,$cid+1000,$row['request_id']),
        'another conversation cannot borrow the completed image notice');

    $q=$pdo->prepare('SELECT expires_at_ms FROM profile_visitor_reply_grants_v1 WHERE id=?');$q->execute([$grantId]);$originalExpiry=(int)$q->fetchColumn();
    usleep(3000);$ended=(int)floor(microtime(true)*1000)-1;
    foreach(['expired','revoked'] as $state){
        $pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET expires_at_ms=?,revoked_at_ms=? WHERE id=?')
            ->execute([$state==='expired'?$ended:$originalExpiry,$state==='revoked'?$ended:null,$grantId]);
        vri_check(vri_public_denied($case),$state.' return grant cannot restore live public image conversation authority');
        pa3_login(1);$_COOKIE=[];$saved=vp3_profile_image_owner_notice_source_v1($pdo,1,$row['request_id'],$cid);$analytics=vri_analytics();
        vri_check($saved!==null&&$saved['source_hash']===$source['source_hash']
            &&vp3_profile_image_owner_notice_v1($pdo,1,$cid,$row['request_id'])['result']['available']
            &&vp3_profile_image_owner_notice_file_v1($pdo,1,$cid,$row['request_id'],'result')['bytes']===edit_png(1024,127),
            $state.' return grant preserves exact private owner image notice and pixels admitted earlier');
        vri_check($analytics['coverage']==='ready'&&$analytics['points']['image_creations_completed']['current']['value']===2
            &&$analytics['points']['image_revisions_completed']['current']['value']===1,
            $state.' return grant does not turn completed image report evidence partial or unknown');
    }
    $bad=$accepted;$bad['visitor_return']['grant_id']=str_repeat('f',32);
    $pdo->prepare('UPDATE profile_agent_handoff_turns_pa3 SET accepted_json=? WHERE id=?')->execute([json_encode($bad,JSON_THROW_ON_ERROR),$turn['id']]);
    vri_check(vp3_profile_image_owner_notice_source_v1($pdo,1,$row['request_id'],$cid)===null
        &&vri_analytics()['points']['image_creations_completed']['current']['coverage']==='partial',
        'changed admission grant removes private image links and reports an evidence gap instead of an invented completion');
    $pdo->prepare('UPDATE profile_agent_handoff_turns_pa3 SET accepted_json=? WHERE id=?')->execute([$turn['accepted_json'],$turn['id']]);
    vri_check(vp3_profile_image_owner_notice_source_v1($pdo,1,$row['request_id'],$cid)['source_hash']===$source['source_hash'],
        'restoring exact saved admission restores the same immutable image proof');
    $writes=0;$pdo->beforeSql=static function(string $sql)use(&$writes):void{if(preg_match('/^\s*(INSERT|UPDATE|DELETE|CREATE|ALTER|DROP|REPLACE)/i',$sql))++$writes;};
    vri_analytics();vp3_profile_image_owner_notices_v1($pdo,1,$cid);
    vp3_profile_image_owner_notice_file_v1($pdo,1,$cid,$row['request_id'],'result');$pdo->beforeSql=null;
    vri_check($writes===0&&count($GLOBALS['editProviderCalls'])===2&&$GLOBALS['pa3ModelCalls']===[]
        &&($GLOBALS['pa3cProviderCalls']??[])===[]&&vp3_profile_visitor_replies_source_v1($pdo,1,$cid)['binding_hash']===$boundSource['binding_hash'],
        'historical image reads perform no writes, transport work or original binding mutation');
    echo 'PROFILE_VISITOR_REPLIES_IMAGE_HISTORY_V1=PASS ('.$imageHistoryChecks.' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
}finally{image_notice_cleanup_v1();}
