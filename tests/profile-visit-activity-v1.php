<?php
declare(strict_types=1);

require_once __DIR__.'/fixtures/profile-image-owner-notice-v1.php';
require_once __DIR__.'/fixtures/profile-visitor-speech-pa4a.php';
require_once dirname(__DIR__).'/includes/profile-visit-confirmation-v1.php';
function visit_summary(int $id): array
{
    $rows=array_values(array_filter(ps_state()['items'],static fn($row)=>$row['id']===$id));
    if(count($rows)!==1)throw new RuntimeException('Expected a single authorized arrival');
    return $rows[0]['visit_activity'];
}
try{
    session_start();
    image_notice_setup_v1();$p=db();
    vp3_profile_call_ensure_schema_pa3c($p);
    $p->exec('CREATE TABLE IF NOT EXISTS user_blocks(blocker_user_id INTEGER,blocked_user_id INTEGER)');
    vp3_profile_speech_ensure_schema_pa4a($p);
    vp3_profile_speech_ensure_schema_pa4a($p);
    $p->exec('CREATE TABLE agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY,conversation_id INTEGER NOT NULL UNIQUE)');
    $p->exec('INSERT INTO agent_main_feeds_v1 VALUES (1,11)');
    $p->exec('ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER NOT NULL DEFAULT 0');
    $GLOBALS['psReady']=false;
    $p->exec('DELETE FROM profile_agent_handoff_presence_pa3');
    $ctx=ps_context();$profile=$ctx['profile'];
    $_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_REFERER']='https://entry.example/landing';
    $ticket=vp3_profile_visit_ticket_v1($p,$profile,null);
    edit_check(strlen($ticket)===32&&pa3_count('profile_speech_items_pa4a')===0,'GET without visibility creates no announcement');
    edit_check(vp3_profile_visit_ticket_v1($p,$profile,pa3_owner())==='','owner views are excluded');
    $_SERVER['REQUEST_METHOD']='POST';
    edit_check(!vp3_profile_visit_receipt_v1($ticket,$profile,['id'=>2]),'login change invalidates page');
    $credential=$_COOKIE['sf_profile_conversation'];unset($_COOKIE['sf_profile_conversation']);
    edit_check(!vp3_profile_visit_receipt_v1($ticket,$profile,null),'missing cookies cannot manufacture visits');
    $_COOKIE['sf_profile_conversation']=$credential;
    $_SERVER['HTTP_SEC_FETCH_SITE']='cross-site';
    edit_check(!vp3_profile_visit_receipt_v1($ticket,$profile,null),'cross-site submission denied');
    unset($_SERVER['HTTP_SEC_FETCH_SITE']);
    $receipt=vp3_profile_visit_receipt_v1($ticket,$profile,null);
    edit_check($receipt&&$receipt['entry']['referrer_host']==='entry.example','original GET attribution survives confirmation');
    $visit=profile_runtime_record_view($p,$profile,null,$receipt['entry']);
    $again=profile_runtime_record_view($p,$profile,null);
    $id=(int)$p->query("SELECT id FROM profile_speech_items_pa4a WHERE kind='arrival'")->fetchColumn();
    edit_check($visit['profile_view_event_id']>0&&$again['profile_view_event_id']===$visit['profile_view_event_id']
        &&pa3_count('chat_messages',"message='Profile visitor announcement.'")===1,'closed Chat receives one saved arrival across tabs');
    edit_check(visit_summary($id)===['songs'=>[],'images'=>0,'chat'=>''],'page alone implies no activity or reply request');
    $job=image_notice_admit_v1();
    edit_check(visit_summary($id)['images']===0,'queued render is not a completed image');
    $result=edit_dispatch($job);
    edit_check(($result['reason']??'')==='completed'&&visit_summary($id)['images']===1,'exact completed image receipt updates the original arrival');
    edit_check(pa3_count('notifications',"type='profile_image_completed'")===1&&visit_summary($id)['chat']==='','image notice remains singular and is not a chat request');
    sleep(2); // Respect the native per-visitor admission interval.
    $m=ps_message('A private question','auto',ps_context());
    $turnId=(int)$m['item']['turn_id'];$turn=vp3_profile_handoff_row_pa3($p,$turnId);
    edit_check(in_array(visit_summary($id)['chat'],['agent','pending','owner'],true),'new native chat status is linked');
    $act=static function(string $operation)use($p,$turnId){
        $turn=vp3_profile_handoff_row_pa3($p,$turnId);
        vp3_profile_handoff_owner_action_pa3($p,ps_owner(),['operation'=>$operation,'request_id'=>bin2hex(random_bytes(16)),
            'conversation_id'=>(int)$turn['conversation_id'],'turn_id'=>$turnId,'revision'=>(int)$turn['version'],'message'=>'Thanks for reaching out.'],true);
    };
    $act('claim');
    edit_check(visit_summary($id)['chat']==='owner','owner claim shows waiting for your reply');
    $act('reply');
    edit_check(visit_summary($id)['chat']==='answered','saved owner reply clears waiting');
    $other=ps_context(0,'c');profile_runtime_record_view($p,$other['profile'],null);
    $id2=(int)$p->query("SELECT MAX(id) FROM profile_speech_items_pa4a WHERE kind='arrival'")->fetchColumn();
    edit_check($id!==$id2&&visit_summary($id2)===['songs'=>[],'images'=>0,'chat'=>''],'different credential in the same CRM session has an independent visit');
    $p->exec("UPDATE profile_visit_turns_v1 SET arrival_item_id=$id2");
    edit_check(visit_summary($id2)===['songs'=>[],'images'=>0,'chat'=>''],'misbound links cannot expose another visitor activity');
    edit_check(pa3_count('chat_messages',"message='Profile visitor announcement.'")===2,'polls, messages and completed images did not duplicate either arrival');
    $p->exec('DROP TABLE profile_visit_turns_v1');
    edit_check(visit_summary($id)['images']===0,'rolling upgrade preserves a basic card without activity storage');
    echo "PROFILE_VISIT_ACTIVITY_V1=PASS ($checks checks)\n";
}finally{image_notice_cleanup_v1();}
