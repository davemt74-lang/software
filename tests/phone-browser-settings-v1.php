<?php
declare(strict_types=1);
require __DIR__.'/phone-contact-management-v1.php';
$pdo->exec('DELETE FROM phone_browser_account_settings_v1');
$initial=vp3_phone_browser_settings_v1($pdo,1);
c($initial['available']&&$initial['enabled']&&$initial['revision']===0,'assigned accounts inherit browser calling On without a saved opt-in');
$other=vp3_phone_browser_settings_v1($pdo,2);
denies(fn()=>api('GET',['action'=>'set_browser_calling','enabled'=>false,'revision'=>0]),405,'GET cannot change browser calling');
foreach([['enabled'=>'false','revision'=>0],['enabled'=>false,'revision'=>-1],['enabled'=>false,'revision'=>'0'],['enabled'=>false,'revision'=>0,'owner_user_id'=>2]] as $bad)
    denies(fn()=>action('set_browser_calling',$bad),422,'malformed or owner-selecting preferences are rejected');
$off=action('set_browser_calling',['enabled'=>false,'revision'=>0])['browser_calling'];
$scope=vp3_phone_workspace_scope_v1($pdo,user(),['agent_id'=>0,'conversation_id'=>11]);
c(!$off['enabled']&&$off['revision']===1&&!array_filter(vp3_phone_workspace_numbers_v1($pdo,$scope),static fn(array $n):bool=>$n['browser_enabled']),'one owner switch disables every assigned line across Agents');
c(vp3_phone_browser_settings_v1($pdo,2)===$other,'another account retains its own calling preference');
denies(fn()=>action('set_browser_calling',['enabled'=>true,'revision'=>0]),409,'a stale second tab cannot overwrite the owner choice');
c(!api('GET')['state']['browser_calling']['enabled'],'ordinary Phone state reads retain the saved Off choice');
vp3_phone_browser_settings_install_v1($pdo);
c(!vp3_phone_browser_settings_v1($pdo,1)['enabled'],'a repeated Database Upgrade preserves the explicit Off choice');
$on=action('set_browser_calling',['enabled'=>true,'revision'=>1])['browser_calling'];
c($on['enabled']&&$on['revision']===2&&vp3_phone_browser_settings_v1($pdo,1)===$on,'the explicit On choice persists in the canonical account row');
vp3_phone_browser_config_save_v1(['api_key_sid'=>'SK'.str_repeat('a',32),'api_key_secret'=>'fixture-secret-for-browser','twiml_app_sid'=>'AP'.str_repeat('b',32)]);
vp3_phone_browser_number_policy_set_v1($pdo,1,true,false);
$before=vp3_phone_browser_settings_v1($pdo,1);
$prepared=action('prepare_call',['number_id'=>1,'to_number'=>'+16025550876','recording_enabled'=>false]);
$off=action('set_browser_calling',['enabled'=>false,'revision'=>$before['revision']])['browser_calling'];
$q=$pdo->prepare('SELECT state,intent_consumed_epoch FROM phone_browser_calls_v1 WHERE public_id=?');$q->execute([$prepared['call']['public_id']]);$call=$q->fetch();$q->closeCursor();
c($call['state']==='canceled'&&(int)$call['intent_consumed_epoch']===0,'Off cancels an unconsumed browser dial intent without a carrier request');
denies(fn()=>action('token',['number_id'=>1]),409,'Off also blocks a fresh owner browser token');
action('set_browser_calling',['enabled'=>true,'revision'=>$off['revision']]);
$form=['AccountSid'=>setting('phone_twilio_account_sid'),'CallSid'=>'CA'.str_repeat('f',32),'From'=>'client:'.vp3_phone_browser_identity_v1(1,0),'call_intent'=>$prepared['connect_params']['call_intent']];
$signature=vp3_phone_sms_twilio_signature_v110(vp3_phone_browser_callback_v1('voice'),$form,'carrier-auth-token-fixture');
c(str_contains(vp3_phone_browser_voice_v1($pdo,$form,$signature),'Hangup'),'turning On again cannot revive the canceled dial intent');
$policy=vp3_phone_browser_policy_v1($pdo,['id'=>1,'owner_user_id'=>1,'agent_id'=>7]);
c($policy['browser_enabled']&&!$policy['recording_enabled'],'browser calling does not grant recording permission');
if($mysql){
    $snapshot=new PDO($dsn,getenv('VP3_PHONE_MYSQL_USER')?:'root',getenv('VP3_PHONE_MYSQL_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $snapshot->beginTransaction();$oldSetting=vp3_phone_browser_settings_v1($snapshot,1);
    // End the locking read, then establish a deliberately older ordinary read snapshot.
    $snapshot->rollBack();$snapshot->beginTransaction();$snapshot->query('SELECT enabled,revision FROM phone_browser_account_settings_v1 WHERE owner_user_id=1')->fetch();
    $currentOff=action('set_browser_calling',['enabled'=>false,'revision'=>$oldSetting['revision']])['browser_calling'];
    denies(fn()=>vp3_phone_browser_settings_save_v1($snapshot,user(),['enabled'=>true,'revision'=>$oldSetting['revision']]),409,'an older MySQL transaction snapshot cannot overwrite a newer account Off');
    $snapshot->rollBack();c(vp3_phone_browser_settings_v1($pdo,1)===$currentOff,'MySQL current-read fencing preserves the newer owner choice');
}
$pdo->exec('DROP TABLE phone_browser_account_settings_v1');
c(!vp3_phone_browser_settings_v1($pdo,1)['available']&&!vp3_phone_browser_settings_ready_v1($pdo),'a missing settings upgrade is reported without runtime DDL');
echo 'PASS account browser calling defaults, owner isolation, revisions, reload and pending-intent revocation ('.($mysql?'MySQL':'SQLite').")\n";
