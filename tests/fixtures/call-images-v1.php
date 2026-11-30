<?php
declare(strict_types=1);
ob_start();ini_set('session.use_cookies','0');ini_set('session.cache_limiter','');
require __DIR__.'/coding-canvas-images-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-browser-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-recording-pipeline-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-agent-workspace-native-v1.php';
require_once dirname(__DIR__,2).'/includes/call-images-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-operator-live-v1.php';
function subscription_entitlement_limit(...$args):?int{return 20;}
function save_setting(string $key,string $value):void{$GLOBALS['imageSettings'][$key]=$value;}
function ai_encrypt_secret(string $s):string{return 'fixture:'.base64_encode($s);}
function ai_decrypt_secret(string $s):string{return base64_decode(substr($s,8),true)?:'';}
function ai_encrypted_secret_state(string $s):string{return ai_decrypt_secret($s)===''?'empty':'ready';}
function call_image_check(bool $yes,string $label):void{if(!$yes)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function call_image_deny(int $code,callable $fn,string $label):void{try{$fn();}catch(Throwable $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;call_image_check(true,$label);return;}throw new RuntimeException('Expected denial: '.$label);}
function call_image_fixture_v1():array
{
    $pdo=db();
    if(isset($GLOBALS['lastCallImageFixture'])){$old=$GLOBALS['lastCallImageFixture'];vp3_operator_live_stop_v1($pdo,$old['scope'],$old['public'],$old['token'],time());}
    $now=time();$public=bin2hex(random_bytes(16));$sid='CA'.bin2hex(random_bytes(16));$child='CA'.bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO phone_browser_calls_v1(public_id,owner_user_id,agent_id,phone_number_id,phone_e164,peer_e164,direction,provider_call_sid,conversation_id,chat_agent_id,state,recording_enabled,created_epoch,updated_epoch) VALUES(?,1,7,1,'+16025550101','+16025550999','outbound',?,11,7,'dialing',0,?,?)")->execute([$public,$sid,$now,$now]);
    $id=(int)$pdo->lastInsertId();$form=['AccountSid'=>setting('phone_twilio_account_sid'),'CallSid'=>$child,'ParentCallSid'=>$sid,'CallStatus'=>'in-progress'];
    $signature=vp3_phone_sms_twilio_signature_v110(vp3_phone_browser_callback_v1('status',['call'=>$public]),$form,'carrier-fixture');
    call_image_check(vp3_phone_browser_status_v1($pdo,$form,$signature,$public)['accepted'],'A signed carrier answer establishes the native call');
    $owner=$pdo->query('SELECT * FROM users WHERE id=1')->fetch();$scope=vp3_phone_workspace_scope_v1($pdo,$owner,['agent_id'=>7,'conversation_id'=>11]);
    $live=vp3_operator_live_start_v1($pdo,$scope,$public,time(),true,true,'both',true,120);
    $part=vp3_operator_participation_start_v1($pdo,$scope,$public,$live['token'],true,'addressed',time(),8,4);
    $ctx=compact('id','public','owner','scope')+['token'=>$live['token'],'participation'=>$part['participation_token']];$GLOBALS['lastCallImageFixture']=$ctx;return $ctx;
}
function call_image_settings_test_v1(array $ctx,?array $save=null):array{return vp3_call_image_settings_v1(db(),$ctx['scope'],$ctx['public'],$ctx['token'],$ctx['participation'],time(),$save);}
function call_image_request_test_v1(array $ctx,string $text,int $seq=1):?array
{
    $stt=static fn(string $pcm):string=>$text;$at=time()+8*$seq;
    $chunk=vp3_operator_live_chunk_v1(db(),$ctx['scope'],$ctx['public'],$ctx['token'],$seq,str_repeat("\0",128000),$at,$stt,static fn():int=>$at,str_repeat("\0",128000));
    return vp3_call_image_decide_v1(db(),$ctx['scope'],$ctx['public'],$ctx['token'],$ctx['participation'],$chunk['receipts'],$at);
}

function call_image_setup_v1(): array
{
    $pdo=db();

    $pdo->exec("ALTER TABLE users ADD COLUMN password_hash VARCHAR(190) DEFAULT 'fixture';ALTER TABLE users ADD COLUMN display_name VARCHAR(100) DEFAULT 'Owner';ALTER TABLE chat_conversations ADD COLUMN title VARCHAR(190) DEFAULT 'Call Chat';ALTER TABLE chat_conversations ADD COLUMN updated_at DATETIME;ALTER TABLE chat_conversations ADD COLUMN created_at DATETIME");
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){$pdo->exec('ALTER TABLE chat_conversations MODIFY id BIGINT UNSIGNED NOT NULL');$pdo->exec('ALTER TABLE chat_messages MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');}
    $auto=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INTEGER AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE phone_cloud_numbers_v100(id INTEGER PRIMARY KEY,provider VARCHAR(24),provider_sid VARCHAR(40),phone_e164 VARCHAR(20),owner_user_id INTEGER,agent_id INTEGER,status VARCHAR(24),voice_enabled INTEGER);
        INSERT INTO phone_cloud_numbers_v100 VALUES(1,'twilio','PNaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','+16025550101',1,7,'ready',1);
        CREATE TABLE phone_sms_threads_v110(id INTEGER PRIMARY KEY,phone_number_id INTEGER,owner_user_id INTEGER,agent_id INTEGER,contact_e164 VARCHAR(20),UNIQUE(phone_number_id,owner_user_id,agent_id,contact_e164));
        CREATE TABLE phone_sms_assignment_migrations_v111(id INTEGER PRIMARY KEY);INSERT INTO phone_sms_assignment_migrations_v111 VALUES(1);
        CREATE TABLE crm_contacts(id $auto,public_id VARCHAR(36),owner_user_id INTEGER,name VARCHAR(120),phone VARCHAR(80),connected_phone_id CHAR(32),status VARCHAR(24),email VARCHAR(190),email_normalized VARCHAR(190),company VARCHAR(190),created_at DATETIME,updated_at DATETIME);
        INSERT INTO crm_contacts(id,public_id,owner_user_id,name,phone,status) VALUES(1,'11111111-1111-4111-8111-111111111111',1,'Caller','+16025550999','active');
        CREATE TABLE phone_voice_calls_v130(id $auto,provider VARCHAR(24),provider_call_sid VARCHAR(40),owner_user_id INTEGER,phone_number_id INTEGER,agent_id INTEGER,caller_e164 VARCHAR(20),called_e164 VARCHAR(20),state VARCHAR(24),created_at DATETIME);
        CREATE TABLE phone_voice_recordings_v130(id $auto,call_id INTEGER,owner_user_id INTEGER,provider VARCHAR(24),provider_recording_sid VARCHAR(40),recording_status VARCHAR(24),duration_seconds INTEGER,created_at DATETIME)");
    $GLOBALS['imageSettings']['phone_twilio_account_sid']='AC'.str_repeat('a',32);$GLOBALS['imageSettings']['phone_twilio_auth_token']=ai_encrypt_secret('carrier-fixture');
    $GLOBALS['imageSettings']['phone_voice_webhook_url_v130']='https://cloud.example/api/phone-voice-inbound-v130.php';
    vp3_phone_workspace_ensure_schema_v1($pdo);vp3_phone_recording_ensure_schema_v1($pdo);vp3_operator_live_ensure_schema_v1($pdo);
    vp3_phone_browser_config_save_v1(['api_key_sid'=>'SK'.str_repeat('b',32),'api_key_secret'=>'api-secret-fixture-123456','twiml_app_sid'=>'AP'.str_repeat('c',32)]);
    vp3_phone_browser_number_policy_set_v1($pdo,1,true,true);$owner=$pdo->query('SELECT * FROM users WHERE id=1')->fetch();
    vp3_phone_recording_save_policy_v1($pdo,$owner,7,['enabled'=>true,'retain_audio'=>true,'transcribe'=>true,'analyze'=>false]);
    vp3_phone_schema_v1($pdo);vp3_phone_agent_workspace_install_v1($pdo);
    $app=canvas_images_fixture_app(); // The explicit installer creates conversation metadata.
    $device=bin2hex(random_bytes(16));$token=vp3_phone_token_v1(random_bytes(32));$now=time();
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at) VALUES(?,1,?,'Caller phone','guest','approved',1,'off',?,?,?)",[$device,vp3_extension_hash_v2000($token),$now,$now+86400,$now]);
    $d=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE id=?',[$device])->fetch();
    vp3_phone_agent_device_grant_v1($pdo,$owner,$d,['device_id'=>$device,'generation'=>1,'expected_revision'=>0,'enabled'=>true,'confirmed'=>true,'agent_id'=>7,'notifications_enabled'=>false],$now);
    $pdo->prepare('UPDATE crm_contacts SET connected_phone_id=? WHERE id=1')->execute([$device]);
    return compact('pdo','owner','device','token','d','app');
}
