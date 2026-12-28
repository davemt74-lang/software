<?php
declare(strict_types=1);

// Start with an opted-in owner and a real, newly posted Image Generator concept.
// The fixture uses a temporary database, private local assets and stub inference.
define('VP3_IMAGE_SUGGESTION_EXPORT',true);
require __DIR__.'/agent-image-visual-findings-v1.php';
require_once dirname(__DIR__).'/includes/phone-push-cloud-v1.php';
$closed=in_array('--closed',$argv,true);
$sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
$now=time();
// Supply the account label and matching FK type missing from the reduced image fixture.
$pdo->exec("ALTER TABLE users ADD display_name VARCHAR(120) DEFAULT 'Owner'");
if(!$sqlite)$pdo->exec('ALTER TABLE chat_conversations MODIFY id BIGINT UNSIGNED NOT NULL');
vp3_main_feed_install_v1($pdo);
vp3_phone_schema_v1($pdo);
$pdo->exec('INSERT INTO agent_main_feeds_v1(owner_user_id,conversation_id) VALUES(1,11)');
$admin=['role'=>'admin','is_active'=>1,'id'=>9];
vp3_phone_push_configure_v1($pdo,$admin,true,$now);
vp3_phone_push_delivery_configure_v1($pdo,$admin,['enabled'=>true,'revision'=>1,'subject'=>'ops@example.test'],$now);
vp3_phone_push_delivery_heartbeat_v1($pdo,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
$cmd=static fn()=>['request_id'=>bin2hex(random_bytes(16))];
$invite=vp3_phone_owner_v1($pdo,1,'invite',$cmd())['invite'];
$claimed=vp3_phone_device_v1($pdo,'','claim',[
    'invite'=>$invite,'name'=>'Local owner','claim_key'=>bin2hex(random_bytes(32))])['device'];
$device=vp3_phone_owner_v1($pdo,1,'approve',$cmd()+['device_id'=>$claimed['id'],
    'generation'=>$claimed['generation'],'role'=>'owner','allow_location'=>false])['device'];
$phone=vp3_phone_row_v1($pdo,1,$device['id']);
$key=hash('sha256',vp3_phone_push_config_v1($pdo)['public_key']);
$sub=['endpoint'=>'https://web.push.apple.com/push_'.bin2hex(random_bytes(16)),
    'expirationTime'=>null,'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],
        'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_push_holder_v1($pdo,$phone,'push_register',[
    'device_id'=>$phone['id'],'subscription_revision'=>0,'confirmed'=>true,'key_id'=>$key,'subscription'=>$sub],$now));
$_SESSION=['user_id'=>1,'auth_password_fingerprint'=>hash('sha256','1:')];
$feed=vp3_main_push_feed_v1($pdo,$owner);
$card=vp3_owner_pwa_cards_v1($pdo,$owner,$feed,$key,$now)[0];
$on=vp3_owner_pwa_control_v1($pdo,$owner,
    ['action'=>'phone_enable','phone'=>$card['ref'],'version'=>$card['version']],$now)['owner_phones'][0];
canvas_pipeline_check($on['enabled']&&$on['agent']==='Fixture Agent','The owner enabled Main Feed alerts for the paired PWA');
$sent=[];
$sender=static function(array $wire)use(&$sent,$sub):array{
    $sent[]=$wire['endpoint']===$sub['endpoint']?'phone':'unexpected';
    return vp3_phone_push_transport_result_v1('accepted','provider_accepted',201,0,true);
};
// Flush the pairing confirmation before measuring image delivery.
vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
$sent=[];
coordination_fixture_presence($closed?'away':'quiet');
if($closed){
    unset($_SESSION);
    $_SERVER['HTTP_X_FIXTURE_ANONYMOUS']=1;
}
canvas_pipeline_check(vp3_initiative_schedule_media_images_v1($pdo,$owner,$policy)==='queued',
    'The regular image scheduler admits a suggestion without clicking Generate');
// The small SQLite workflow fixture defaults pause_requested_at to an empty string.
if($sqlite)$pdo->exec("UPDATE agent_workflow_runs SET pause_requested_at=NULL
    WHERE source_kind='image_generation' AND pause_requested_at=''");
$poll=agent_worker_cloud_poll_v1910($pdo,$owner,25);
$claim=$poll['claim']??null;
$run=$claim?agent_worker_cloud_active_row_v1910($pdo,$owner,$claim):null;
canvas_pipeline_check(($run['action_capability_key']??null)==='images.generate'
    &&!(int)$pdo->query("SELECT COUNT(*) FROM vp3_main_pending_v2 WHERE kind='image_ready'")->fetchColumn(),
    'Cloud picked up the image job and there is no premature completion alert');
$calls=0;
$finished=vp3_image_execute_v1($pdo,$owner,$claim,static function($url,$body)use(&$calls){
    ++$calls;
    return image_fixture_response_v1($body['size']);
});
canvas_pipeline_check($calls===1&&$finished['ok']&&!vp3_image_auto_scan($pdo,$owner,7,11,$pref),
    'The simulated image completed once and rescanning does not authorize another image');
for($i=0;$i<3;$i++)vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
$rows=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_feed'")->fetchAll(PDO::FETCH_ASSOC);
canvas_pipeline_check($sent===['phone']&&count($rows)===1&&$rows[0]['device_id']===$phone['id']
    &&$rows[0]['source_id']==='image_ready:'.$run['source_key']&&$rows[0]['provider_state']==='accepted',
    'Repeated worker passes send the completed generation to the owner PWA once through the mock transport');
$caption=vp3_owner_pwa_caption_v1($pdo,$phone,vp3_phone_push_delivery_event_source_v1($rows[0]),time(),true);
canvas_pipeline_check($caption['title']===$on['agent']&&str_contains($caption['body'],'image is ready')
    &&str_contains($caption['body'],substr($mockPrompt,0,24)),'The allowed preview names the agent and describes the completed image');
$dir=media_studio_ensure_user_root(1);
foreach(glob($dir.'/generated-*.png') as $file)unlink($file);
rmdir($dir);rmdir(dirname($dir));
echo 'IMAGE_OWNER_PWA='.($closed?'CLOSED':'OPEN')." PASS\n";
