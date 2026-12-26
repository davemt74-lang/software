<?php
declare(strict_types=1);
// The profile fixture fakes inference. Keep push credentials in memory and
// substitute the network exchange, retaining the real owner/worker lifecycle.
require __DIR__.'/fixtures/profile-visitor-speech-pa4a.php';
require_once dirname(__DIR__).'/includes/phone-push-cloud-v1.php';
function ai_master_key(bool $create=false): string{static $key;return $key??=random_bytes(32);}
function ai_encrypt_secret_with_key(string $plain,string $key): string
{
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce.sodium_crypto_secretbox($plain,$nonce,$key));
}
function ai_decrypt_secret_with_key(string $cipher,string $key): string
{
    $bytes=base64_decode($cipher,true);
    return sodium_crypto_secretbox_open(substr($bytes,24),substr($bytes,0,24),$key);
}
$checks=0;
function pa3_check(bool $ok,string $what):void{if(!$ok)throw new RuntimeException($what);$GLOBALS["checks"]++;}
ps_reset();$pdo=db();$now=time();$owner=ps_owner();
$closed=in_array('--closed',$argv,true);
// Match the application foreign key type in the reduced Profile fixture.
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('ALTER TABLE chat_conversations MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
vp3_main_feed_install_v1($pdo);
vp3_phone_schema_v1($pdo);
$pdo->exec("INSERT INTO agent_main_feeds_v1(owner_user_id,conversation_id) VALUES(1,11)");
$pdo->exec("UPDATE user_agents SET display_name='Fixture Owl' WHERE id=7");
$pdo->exec("INSERT INTO role_permissions(role,permission_key) VALUES('admin','users.manage')");
$admin=['role'=>'admin','is_active'=>1,'id'=>9];
vp3_phone_push_configure_v1($pdo,$admin,true,$now);
vp3_phone_push_delivery_configure_v1($pdo,$admin,['enabled'=>true,'revision'=>1,'subject'=>'ops@example.test'],$now);
vp3_phone_push_delivery_heartbeat_v1($pdo,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
$cmd=static fn()=>['request_id'=>bin2hex(random_bytes(16))];
$invite=vp3_phone_owner_v1($pdo,1,'invite',$cmd())['invite'];
$claimed=vp3_phone_device_v1($pdo,'','claim',['invite'=>$invite,'name'=>'Local owner','claim_key'=>bin2hex(random_bytes(32))])['device'];
$device=vp3_phone_owner_v1($pdo,1,'approve',$cmd()+['device_id'=>$claimed['id'],'generation'=>$claimed['generation'],'role'=>'owner','allow_location'=>false])['device'];
$pdo->exec("UPDATE vp3_phone_notification_preferences_v1 SET approval_ref=NULL");
$d=vp3_phone_row_v1($pdo,1,$device['id']);
$key=hash('sha256',vp3_phone_push_config_v1($pdo)['public_key']);
$sub=['endpoint'=>'https://web.push.apple.com/push_'.bin2hex(random_bytes(16)),
    'expirationTime'=>null,'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_push_holder_v1($pdo,$d,'push_register',[
    'device_id'=>$d['id'],'subscription_revision'=>0,'confirmed'=>true,'key_id'=>$key,'subscription'=>$sub],$now));
$feed=vp3_main_push_feed_v1($pdo,$owner);
$phone=vp3_owner_pwa_cards_v1($pdo,$owner,$feed,$key,$now)[0];
$toggle=static fn($card,$action)=>vp3_owner_pwa_control_v1($pdo,$owner,
    ['action'=>'phone_'.$action,'phone'=>$card['ref'],'version'=>$card['version']],time())['owner_phones'][0];
pa3_login(1);
$on=$toggle($phone,'enable');
pa3_check($on['enabled']&&$on['agent']==='Fixture Owl','Enabled the Main Feed grant without a desktop subscription.');
if($closed){$pdo->exec('DELETE FROM profile_agent_handoff_presence_pa3');unset($_SESSION);}
$ctx=ps_context(2);
ps_page($ctx);
ps_message('Can we discuss a portrait? artist@example.test https://example.test/private OTP 654321','auto',$ctx);
if(!$closed)pa3c_offer('visitor',$ctx,'video');
if($closed)unset($_SESSION);else pa3_login(1);
$sent=[];
$sender=static function(array $wire)use(&$sent,$sub):array{
    $sent[]=$wire['endpoint']===$sub['endpoint']?'phone':'unexpected';
    return vp3_phone_push_transport_result_v1('accepted','provider_accepted',201,0,true);
};
$drain=static function()use($pdo,$sender):void{
    for($i=0;$i<3;$i++)vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
};
$drain();
$count=$closed?2:3;
pa3_check($sent===array_fill(0,$count,'phone'),'One owner delivery per distinct card through the push worker.');
pa3_check(!(int)$pdo->query('SELECT COUNT(*) FROM vp3_main_push_v1')->fetchColumn(),'The phone works without a desktop subscription.');
$queue=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_feed' ORDER BY source_id")->fetchAll(PDO::FETCH_ASSOC);
pa3_check(count($queue)===$count,'Only the owner feed receives these cards.');
$bodies=[];
foreach($queue as $event){
    $source=vp3_phone_push_delivery_event_source_v1($event);
    $caption=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true);
    $private=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),false);
    pa3_check($caption['title']==='Fixture Owl'&&$private['title']==='Fixture Owl','Configured agent title in both modes.');
    pa3_check(!preg_match('/example\.test|654321/u',$caption['body']),'URLs, email addresses and verification codes stay off the lock screen.');
    pa3_check(str_contains($caption['body'],'Visitor A')&&!str_contains($private['body'],'Visitor A')
        &&!str_contains($private['body'],'portrait'),'Names and chat excerpts respect preview preferences.');
    pa3_check(!str_contains(json_encode($event),'portrait'),'The outbox stores references, not profile message text.');
    $bodies[]=$caption['body'];
}
pa3_check(str_contains($bodies[0],'visited your profile')&&str_contains($bodies[0],'First recorded'),'Specific arrival caption.');
pa3_check(str_contains($bodies[1],'Profile chat')&&str_contains($bodies[1],'portrait'),'Chat preview identifies the visitor request.');
if(!$closed)pa3_check(str_contains($bodies[2],'Incoming profile video call'),'Current video call offer.');
$pdo->exec('UPDATE user_profiles SET share_visit_identity=0 WHERE user_id=2');
foreach($queue as $event){
    $source=vp3_phone_push_delivery_event_source_v1($event);
    $caption=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true);
    pa3_check($caption!==null&&!str_contains($caption['body'],'Visitor A'),'Withdrawn visitor disclosure is honored at delivery.');
}
ps_page(ps_context(2));$drain();
pa3_check(count($sent)===$count,'Page reload and queue replay do not re-alert.');
if(!$closed){
    ps_tick(100000,false);
    $late=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true);
    pa3_check(str_contains($late['body'],'Missed profile video call'),'Delayed worker never advertises an expired call as ringing.');
}
// A guest with no disclosed identity should get the same owner routing even
// when narration is unavailable. No browser, voice or mic is required.
$GLOBALS['psReady']=false;
$anonymous=static function(string $browser)use($pdo):array{
    pa3_login(0);
    $_COOKIE=['sf_profile_visitor'=>str_repeat($browser,64),'sf_profile_conversation'=>str_repeat($browser,64)];
    return vp3_profile_agent_public_context_v110($pdo,profile_by_username($pdo,'fixture-owner'),null);
};
$guest=$anonymous('d');
ps_page($guest);
ps_message('Can I book a session?','agent',$guest);
unset($_SESSION);$drain();
pa3_check(count($sent)===$count+2,'Anonymous arrival and Agent-only chat each produce an owner alert without speech.');
$more=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_feed' ORDER BY source_id")->fetchAll(PDO::FETCH_ASSOC);
$guestText=[];
foreach(array_slice($more,$count) as $event){
    $ref=vp3_phone_push_delivery_event_source_v1($event);
    $guestText[]=vp3_owner_pwa_caption_v1($pdo,$d,$ref,time(),true)['body'];
}
pa3_check(str_contains($guestText[0],'A visitor visited your profile.')&&str_contains($guestText[1],'book a session')
    &&!str_contains(implode(' ',$guestText),'Visitor A'),'Anonymous previews never inherit another visitor identity.');
$count+=2;
ps_page($anonymous('e'));
pa3_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_alert_targets_v4 WHERE reason='waiting'")->fetchColumn()===1,'Another visitor has a pending alert.');
pa3_login(1);
$off=$toggle($on,'disable');
unset($_SESSION);
$drain();
pa3_check(!$off['enabled']&&count($sent)===$count,'Turning off the owner switch cancels queued profile alerts.');
pa3_check(vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true)===null,'Old grants cannot fetch previews after revocation.');
pa3_check(!$GLOBALS['psProviderCalls'],'Posting and notifying never start a speech provider.');
echo 'PROFILE_MAIN_FEED_ALERT_V1=PASS '.($closed?'owner session absent':'Chat open')." ($checks checks)\n";
