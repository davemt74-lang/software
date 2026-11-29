<?php
declare(strict_types=1);
$config=$argv[2]??throw new RuntimeException('Fixture configuration is required.');
if(($argv[1]??'')==='cleanup'){require __DIR__.'/profile-handoff-api-pa3-db.php';exit;}
putenv('VP3_PA3_CONFIG='.$config);define('VP3_PROFILE_VISITOR_REPLIES_HELPERS_ONLY',true);
require __DIR__.'/profile-visitor-replies-v1.php';
$GLOBALS['vrConfig']=['send_profile_reply_email'=>true,'email'=>'fixture-sender@example.test','base_url'=>'https://profile.example.test'];
$statePath=$config.'.cases.json';$mailPath=$config.'.mail.json';
$action=$argv[1]??'';
if($action==='init'){
    vr_reset();$guest=vr_new(0,'b');$member=vr_new(2,'a');
    $cases=['guest'=>array_diff_key($guest,['ctx'=>1]),'member'=>array_diff_key($member,['ctx'=>1]),'driver'=>$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)];
    file_put_contents($statePath,json_encode($cases,JSON_THROW_ON_ERROR));file_put_contents($mailPath,'[]');echo json_encode($cases,JSON_THROW_ON_ERROR);exit;
}
$cases=json_decode((string)file_get_contents($statePath),true,512,JSON_THROW_ON_ERROR);
if($action==='deliver'){
    $mail=json_decode((string)file_get_contents($mailPath),true,512,JSON_THROW_ON_ERROR);
    $result=vp3_profile_visitor_replies_maintenance_v1($pdo,20,static function(array $item)use(&$mail):bool{if(db()->inTransaction())throw new RuntimeException('Mail ran inside transaction.');$mail[]=$item;return true;});
    file_put_contents($mailPath,json_encode($mail,JSON_THROW_ON_ERROR));echo json_encode(['result'=>$result,'mail'=>$mail],JSON_THROW_ON_ERROR);exit;
}
if($action==='reply'){
    $case=$cases[$argv[3]??'guest'];$result=vr_reply($case,$argv[4]??'This is the exact owner answer sent by email.');
    echo json_encode($result,JSON_THROW_ON_ERROR);exit;
}
if($action==='snapshot'){
    $out=[];foreach(['profile_agent_messages','profile_agent_handoff_turns_pa3','profile_agent_handoff_operations_pa3','profile_visitor_reply_subscriptions_v1','profile_visitor_reply_events_v1','profile_visitor_reply_tokens_v1','profile_visitor_reply_grants_v1','crm_contacts','crm_contact_emails','crm_contact_events_v1','profile_visitor_reply_crm_links_v1','browser_notifications_v2080'] as $table)$out[$table]=$pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($out,JSON_THROW_ON_ERROR);exit;
}
if($action==='age_initial_visitor'){
    // The email-return journey represents a later visit. A fast fixture run
    // must not accidentally send its continuation inside the real cooldown.
    // Date only the original visitor seed; never rewrite an owner reply or an
    // immutable admission/credential proof to make the continuation pass.
    $case=$cases['guest'];$pdo->beginTransaction();
    try{
        $turn=vp3_profile_handoff_row_pa3($pdo,(int)$case['turn_id']);
        if(!$turn||(int)$turn['owner_user_id']!==1||(int)$turn['conversation_id']!==(int)$case['cid']
            ||(int)$turn['visitor_message_id']!==(int)$case['visitor_message_id']||(int)$turn['visitor_user_id']!==0)throw new RuntimeException('The exact guest seed admission is unavailable.');
        vp3_profile_agent_accepted_context_pa3($pdo,$turn,false,true);
        $read=$pdo->prepare('SELECT * FROM profile_agent_messages WHERE id=? AND conversation_id=?');
        $read->execute([(int)$case['visitor_message_id'],(int)$case['cid']]);$before=$read->fetch(PDO::FETCH_ASSOC);
        if(!$before||$before['sender_type']!=='visitor'||(int)($before['sender_user_id']??0)!==0)throw new RuntimeException('The exact guest seed message is unavailable.');
        $pdo->prepare("UPDATE profile_agent_messages SET created_at='2001-01-01 00:00:00' WHERE id=? AND conversation_id=? AND sender_type='visitor'")
            ->execute([(int)$case['visitor_message_id'],(int)$case['cid']]);
        $read->execute([(int)$case['visitor_message_id'],(int)$case['cid']]);$after=$read->fetch(PDO::FETCH_ASSOC);
        $expected=$before;$expected['created_at']='2001-01-01 00:00:00';
        if($after!==$expected||vp3_profile_handoff_row_pa3($pdo,(int)$case['turn_id'])!==$turn)throw new RuntimeException('Dating the seed changed a canonical binding.');
        vp3_profile_agent_accepted_context_pa3($pdo,$turn,false,true);
        $pdo->commit();
        echo json_encode(['conversation_id'=>(int)$case['cid'],'visitor_message_id'=>(int)$case['visitor_message_id'],
            'created_at_before'=>$before['created_at'],'created_at_after'=>$after['created_at'],'accepted_proof_valid'=>true,'turn_unchanged'=>true],JSON_THROW_ON_ERROR);exit;
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
}
if($action==='age_history'){
    $cid=(int)$cases['guest']['cid'];$q=$pdo->prepare("INSERT INTO profile_agent_messages(conversation_id,sender_type,sender_user_id,message,created_at) VALUES(?,'agent',NULL,?,?)");
    for($i=0;$i<260;$i++)$q->execute([$cid,'Later history '.$i,gmdate('Y-m-d H:i:s')]);exit;
}
if($action==='revoke'){
    $pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET revoked_at_ms=? WHERE conversation_id=?')->execute([vp3_profile_visitor_replies_now_v1(),$cases['guest']['cid']]);exit;
}
throw new RuntimeException('Unknown fixture action.');
