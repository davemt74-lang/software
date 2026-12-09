<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/contact-email-followup.php';
require_once dirname(__DIR__,2).'/includes/companion-tools-schema.php';
$pdo->exec("CREATE TABLE crm_contacts(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,name VARCHAR(120),email VARCHAR(190),status VARCHAR(24));
    INSERT INTO crm_contacts VALUES(71,1,'Jordan Lee','current@example.test','active'),(72,1,'Casey Park','','active')");
vp3_companion_tools_schema($pdo);
$pdo->exec("INSERT INTO vp3_contact_cards (id,owner_id,contact_id,request_id,fingerprint,image,created_epoch) VALUES
    (601,1,71,'scan-one','one','a',1000),(602,1,71,'scan-two','two','b',2000);
    INSERT INTO vp3_card_scan_emails VALUES(602,'expo@example.test');
    INSERT INTO vp3_contact_meeting_notes(owner_id,contact_id,scan_id,request_id,note,search_text,created_epoch) VALUES
    (1,71,601,'note-one','First visit',' first ',1000),(1,71,602,'note-two','Requested samples',' samples ',2000)");
$second=vp3_contact_followup_source($pdo,1,71,null);
composer_check($second['scan']===602 && $second['recipient']==='expo@example.test' && $second['notes']===['Requested samples'],'latest meeting keeps its address and only its own note');
composer_check(vp3_contact_followup_source($pdo,1,71,601)['recipient']==='current@example.test','legacy scans fall back to current contact email');
composer_reject(404,static fn()=>vp3_contact_followup_source($pdo,2,71,602),'other owner cannot open encounter');
composer_reject(404,static fn()=>vp3_contact_followup_source($pdo,1,72,602),'contact cannot borrow another encounter');
$link=vp3_contact_followup_create($pdo,$owner,71,602,'followup',$key);
composer_check($link===vp3_contact_followup_create($pdo,$owner,71,602,'introduction',$key),'two devices select one canonical encounter draft');
$noScan=vp3_contact_followup_create($pdo,$owner,72,0,'introduction',$key);
composer_check($noScan['draft_id']!==$link['draft_id'],'introduction supports a contact with no scan or address');
$deviceKey='other-device-review-key';
$read=static fn(string $k)=>vp3_contact_followup_draft($pdo,$owner,$link,['action'=>'review'],$k);
$phone=$read($key);$desktop=$read($deviceKey);
composer_check($phone['id']===$desktop['id'] && $desktop['to']==='expo@example.test','second device opens the reviewed scan address');
$updated=vp3_contact_followup_draft($pdo,$owner,$link,['action'=>'compose_save','to'=>$phone['to'],'subject'=>'Expo samples','body'=>'I can send the sample on Friday.','attachment_ids'=>[],'review_token'=>$phone['review_token']],$key);
composer_reject(409,static fn()=>vp3_contact_followup_draft($pdo,$owner,$link,['action'=>'confirm','confirmed'=>true,'watch_replies'=>false,'review_token'=>$desktop['review_token']],$deviceKey,$noProvider),'stale desktop cannot send an earlier edit');
$calls=0;$fixtureSend=static function($method,$url,$headers,$payload,$form)use(&$calls){
    if($method!=='POST'||$url!==VP3_GMAIL_API_V1.'/messages/send')throw new RuntimeException('Unexpected provider action');
    $calls++;return ['status'=>200,'json'=>['id'=>'contact_approved_once','threadId'=>'contact_thread']];
};
$confirm=['action'=>'confirm','confirmed'=>true,'watch_replies'=>false,'review_token'=>$updated['review_token']];
$done=vp3_contact_followup_draft($pdo,$owner,$link,$confirm,$key,$fixtureSend);
vp3_contact_followup_draft($pdo,$owner,$link,$confirm,$key,$fixtureSend);
composer_check($calls===1 && $done['sent_at']>0 && $done['sent_at']===$read($deviceKey)['sent_at'],'cross-device Sent time and idempotent send use the provider receipt');
$priority=vp3_contact_followup_priority($pdo,$owner,'current@example.test');
$operation=['address'=>'current@example.test','binding'=>$priority['binding'],'action'=>'priority_add'];
vp3_contact_followup_set_priority($pdo,$owner,71,$operation);
vp3_contact_followup_set_priority($pdo,$owner,71,$operation);
$priority=vp3_contact_followup_priority($pdo,$owner,'current@example.test');
composer_check($priority['listed'] && count(array_keys($priority['policy']['rules']['senders'],'current@example.test'))===1
    && agent_connection_gmail_inbox_priority_matches_v1(['from'=>'Jordan <current@example.test>'],$priority['policy']['rules'])!==[],
    'contact priority updates the canonical incoming Gmail watch exactly once');
$operation['action']='priority_remove';vp3_contact_followup_set_priority($pdo,$owner,71,$operation);
composer_check(!vp3_contact_followup_priority($pdo,$owner,'current@example.test')['listed'],'removing the sender updates the same policy');
