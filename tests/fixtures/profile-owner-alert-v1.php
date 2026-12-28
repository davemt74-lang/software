<?php
declare(strict_types=1);
// The profile fixture fakes inference. Keep push credentials in memory and
// substitute the network exchange, retaining the real owner/worker lifecycle.
require __DIR__.'/profile-visitor-speech-pa4a.php';
require_once dirname(__DIR__,2).'/includes/phone-push-cloud-v1.php';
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
