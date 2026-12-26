<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-browser-phone-v1.php';
require_once __DIR__.'/fixtures/owner-alert-install-v3.php';
require_once dirname(__DIR__).'/includes/main-feed-push-worker-v1.php';

// Run the signed provider callbacks through the real call and Chat producers.
// The browser subscription and owner PWA grants are local. No network requests.
profile_phone_fixture_reset_v1();
install_alert_target_v3($pdo,1);
$pdo->exec('CREATE TABLE agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY, conversation_id INTEGER UNIQUE)');
$pdo->exec('ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER DEFAULT 0');
$pdo->exec('CREATE TABLE vp3_phone_devices_v1(id CHAR(32),owner_user_id INTEGER,token_hash CHAR(64),device_role VARCHAR(12),device_status VARCHAR(12),expires_at BIGINT)');
$pdo->exec('CREATE TABLE vp3_phone_controls_v1(device_id CHAR(32),owner_user_id INTEGER,policy TEXT)');
$pdo->exec('CREATE TABLE vp3_alert_targets_v4(owner_user_id INTEGER,channel VARCHAR(8),destination CHAR(32),grant_ref CHAR(32),kind VARCHAR(50),source_ref VARCHAR(64),
    created_epoch BIGINT,checked_epoch BIGINT,next_epoch BIGINT,reason VARCHAR(48),PRIMARY KEY(owner_user_id,channel,destination,grant_ref,kind,source_ref))');
foreach([0,8] as $agent){
    $device=str_repeat((string)$agent,32);
    $policy=['main_alerts_v1'=>['enabled'=>true,'id'=>md5($device),'since'=>time()-30,'agent'=>$agent]];
    $pdo->prepare("INSERT INTO vp3_phone_devices_v1 VALUES(?,1,?,'owner','approved',?)")->execute([$device,hash('sha256',$device),time()+900]);
    $pdo->prepare('INSERT INTO vp3_phone_controls_v1 VALUES(?,1,?)')->execute([$device,json_encode($policy,JSON_THROW_ON_ERROR)]);
}
foreach(['owner','voicemail'] as $route){
    $online=$route==='owner';
    if(!$online)profile_phone_fixture_reset_v1();
    $chat=$online?14:12;
    $pdo->prepare('INSERT INTO agent_main_feeds_v1 VALUES(1,?)')->execute([$chat]);
    $feed=vp3_saved_main_feed_v1($pdo,1);
    if($online)$pdo->prepare('INSERT INTO phone_browser_presence_v1(owner_user_id,last_epoch,conversation_id,chat_agent_id) VALUES(1,?,14,0)')->execute([time()]);
    $prepared=vp3_profile_browser_phone_prepare_v1($pdo,pa3_context($online?2:0),profile_phone_fixture_input_v1('incoming-'.$route));
    $form=profile_phone_fixture_voice_form_v1($prepared,'parent-'.$route);
    try{
        vp3_phone_browser_voice_v1($pdo,$form,'forged');
        throw new LogicException('Forged signature accepted.');
    }catch(RuntimeException $e){
        pa3_check(str_contains($e->getMessage(),'signature')&&pa3_count('vp3_main_pending_v2')===0&&pa3_count('vp3_alert_targets_v4')===0,"$route rejects unsigned calls before queuing");
    }
    $signature=profile_phone_fixture_signature_v1('voice',$form);
    $xml=vp3_phone_browser_voice_v1($pdo,$form,$signature);
    $call=vp3_profile_browser_phone_row_v1($pdo,$prepared['call']['id']);
    pa3_check(str_contains($xml,$online?'<Client ':'<Record ')&&$call['route_kind']===$route,"$route signed incoming call gets the expected route");
    $post=$pdo->query("SELECT m.* FROM chat_messages m JOIN phone_browser_deliveries_v1 d ON d.chat_message_id=m.id WHERE d.owner_user_id=1 AND d.conversation_id=$chat")->fetch(PDO::FETCH_ASSOC);
    $context=json_decode((string)$post['context_json'],true,24,JSON_THROW_ON_ERROR);
    pa3_check(($context['phone_v1']['profile_incoming']??null)===true&&$context['phone_v1']['kind']==='call',"$route call card carries verified Profile origin");
    $queued=$pdo->query('SELECT * FROM vp3_main_pending_v2')->fetchAll(PDO::FETCH_ASSOC);
    pa3_check(count($queued)===1&&$queued[0]['installation']===str_repeat('a',32)&&$queued[0]['kind']==='agent_post'&&$queued[0]['source_ref']===(string)$post['id'],"$route queues exactly this owner's card once");
    $targets=$pdo->query('SELECT * FROM vp3_alert_targets_v4')->fetchAll(PDO::FETCH_ASSOC);
    pa3_check(count($targets)===1&&$targets[0]['channel']==='owner'&&$targets[0]['destination']===str_repeat($online?'0':'8',32)
        &&$targets[0]['reason']==='waiting'&&$targets[0]['kind']==='agent_post'&&$targets[0]['source_ref']===(string)$post['id'],
        "$route creates one owner PWA alert for the matching agent only");
    $caption=static fn()=>vp3_main_push_caption_v1($pdo,['id'=>1],$feed,$post,time(),true);
    pa3_check($caption()===($online?'Incoming phone call from your profile.':'A profile caller reached voicemail.'),"$route worker identifies current route");
    $native=static fn()=>vp3_main_native_v2($pdo,$feed+['owner_user_id'=>1,'allow_preview'=>false],$queued[0],time());
    pa3_check($native()===['body'=>$caption(),'conversation'=>$chat,'message'=>(int)$post['id']],"$route native owner alert resolves the saved card without needing a private preview");
    pa3_check(vp3_main_push_caption_v1($pdo,['id'=>4],$feed,$post,time(),true)===null,"$route another owner cannot project this card");
    $pdo->exec('DELETE FROM vp3_main_pending_v2');
    $pdo->exec('DELETE FROM vp3_alert_targets_v4');
    pa3_check(vp3_phone_browser_voice_v1($pdo,$form,$signature)===$xml&&pa3_count('phone_browser_deliveries_v1')===1&&pa3_count('vp3_main_pending_v2')===0&&pa3_count('vp3_alert_targets_v4')===0,"$route carrier replay after queue drain cannot post or alert again");
    $pdo->exec("UPDATE chat_conversations SET is_shared=1 WHERE id=$chat");
    pa3_check($caption()===null&&$native()===null,"$route no alert after private access is revoked");
    $pdo->exec("UPDATE chat_conversations SET is_shared=0 WHERE id=$chat");
    pa3_check($caption()!==null,"$route original private feed restores source validation");
    if($online){
        $leg=vp3_phone_browser_call_by_sid_v1($pdo,$form['CallSid']);
        pa3_check(profile_phone_fixture_child_v1($leg,'answered')['accepted']&&$caption()===null&&$native()===null,'Owner pickup suppresses obsolete ringing alert');
    }else{
        pa3_check(profile_phone_fixture_parent_v1($form['CallSid'])['accepted']&&$caption()==='A visitor called through your profile.','Completed call cannot project a live ring or voicemail in progress');
    }
    $pdo->exec('DELETE FROM agent_main_feeds_v1');
}
profile_phone_fixture_reset_v1();
$pdo->exec('INSERT INTO agent_main_feeds_v1 VALUES(1,14)');
$prepared=vp3_profile_browser_phone_prepare_v1($pdo,pa3_context(),profile_phone_fixture_input_v1('revoked-line'));
$pdo->exec('UPDATE profile_phone_settings_v1 SET enabled=0');
[$xml]=profile_phone_fixture_voice_v1($prepared,'revoked-line-parent');
pa3_check(str_contains($xml,'Hangup')&&pa3_count('phone_browser_deliveries_v1')===0&&pa3_count('vp3_main_pending_v2')===0
    &&pa3_count('vp3_alert_targets_v4')===0,'Signed call after line revocation creates no Chat card, browser alert or owner phone alert');

echo 'PROFILE_LINE_MAIN_FEED_V1=PASS ('.$checks." checks)\n";
