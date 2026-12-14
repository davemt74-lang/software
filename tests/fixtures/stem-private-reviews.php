<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
$root=sys_get_temp_dir().'/stem-revisions-'.bin2hex(random_bytes(8));
mkdir($root.'/private',0700,true);define('STONEFELLOW_ROOT',$root);
file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
register_shutdown_function(static function()use($root):void{unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);});
require_once dirname(__DIR__,2).'/includes/ai-settings.php';
require_once __DIR__.'/stem-master.php';
require_once dirname(__DIR__,2).'/includes/stem-learning.php';
function verify_revision(bool $ok,string $ids=''):void{
    if(!$ok)throw new RuntimeException('Failed revision checks '.$ids);
    if($ids!=='')echo 'REVISION_CHECKS '.$ids.PHP_EOL;
}
function denied(callable $test,int $status):bool{
    try{$test();}catch(DomainException|RuntimeException $error){
        if($error instanceof PDOException||$error->getCode()!==$status)throw $error;
        return true;
    }
    throw new RuntimeException('Expected denial '.$status);
}
$p=db();$push=$p->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
$rev=master_seed($push);$now=time();$d=str_repeat('a',32);
$p->exec("INSERT INTO stem_mix_saves(id,user_id,track_id,mix_name,mix_json) VALUES(8,11,1,'Before revision','{}');
    ALTER TABLE tracks ADD COLUMN title VARCHAR(100); UPDATE tracks SET title='Private sound test' WHERE id=1");
$device=$p->query("SELECT * FROM vp3_phone_devices_v1 WHERE id='$d'")->fetch();
if($push){
    $admin=['role'=>'admin','is_active'=>1];
    vp3_phone_push_configure_v1($p,$admin,true,$now);
    vp3_phone_push_delivery_configure_v1($p,$admin,['enabled'=>true,'subject'=>'mailto:fixture@example.com','revision'=>1],$now);
    vp3_phone_push_delivery_heartbeat_v1($p,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
    $sub=['endpoint'=>'https://web.push.apple.com/RevisionFixture'.$d,'expirationTime'=>null,
        'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
    vp3_phone_transaction_v1($p,static fn()=>vp3_phone_push_holder_v1($p,$device,'push_register',['device_id'=>$d,'subscription_revision'=>0,
        'confirmed'=>true,'key_id'=>hash('sha256',vp3_phone_push_config_v1($p)['public_key']),'subscription'=>$sub],$now));
    vp3_phone_notification_choice_v1($p,$device,false);
}
$owner=static fn(string $action,array $args=[],?string $bytes=null,int $user=11)=>vp3_phone_transaction_v1($p,
    static fn()=>stem_master_owner($p,['id'=>$user],$args+['action'=>$action,'track'=>1,'goal'=>'natural','revision'=>$rev],$bytes));
$phone=static function(string $action,array $args=[],string $key='a')use($p){
    return vp3_phone_transaction_v1($p,static function()use($key,$action,$args,$p){
        $scope=vp3_phone_agent_device_scope_v1($p,str_repeat($key,43),str_repeat($key,32),true,time());
        stem_master_check($scope!==null,403);
        return stem_master_holder($p,$scope,$args+['device_id'=>str_repeat($key,32),'generation'=>1,'action'=>$action]);
    });
};
$list=static fn()=>$owner('revision_list');
