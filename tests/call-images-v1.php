<?php
declare(strict_types=1);
ob_start();ini_set('session.use_cookies','0');ini_set('session.cache_limiter','');
require __DIR__.'/fixtures/coding-canvas-images-v1.php';
require_once dirname(__DIR__).'/includes/phone-browser-v1.php';
require_once dirname(__DIR__).'/includes/phone-recording-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-native-v1.php';
require_once dirname(__DIR__).'/includes/call-images-v1.php';
require_once dirname(__DIR__).'/includes/agent-operator-live-v1.php';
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
$checks=0;$calls=0;
try{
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
    $ctx=call_image_fixture_v1();$settings=call_image_settings_test_v1($ctx);
    call_image_check(!$settings['enabled']&&$settings['phone_available'],'Images start off even when a phone is approved');
    $pdo->prepare('UPDATE phone_operator_live_sessions_v1 SET pending_seq=1 WHERE call_id=?')->execute([$ctx['id']]);
    call_image_check(call_image_settings_test_v1($ctx)['phone_available'],'An in-flight caption does not block metadata-only image settings');
    $pdo->prepare('UPDATE phone_operator_live_sessions_v1 SET pending_seq=0 WHERE call_id=?')->execute([$ctx['id']]);

    call_image_check(call_image_request_test_v1($ctx,'Agent, create an image of a desert sunrise')['image_update']===false,'Off permission cannot queue image work');
    call_image_check((int)$pdo->query('SELECT COUNT(*) FROM agent_image_generations_v1')->fetchColumn()===0,'Off requests make no canonical or provider job');
    call_image_check(vp3_call_image_plan_v1('Agent, create an image of a mountain tomorrow')===null,'Deferred call instructions do not create paid work');
    call_image_check(vp3_call_image_plan_v1('Agent, create an image of https://example.com')===null,'Untrusted URLs cannot become image tools');
    call_image_settings_test_v1($ctx,['enabled'=>true,'send_to_phone'=>true,'expected_revision'=>0]);
    call_image_deny(409,fn()=>call_image_settings_test_v1($ctx,['enabled'=>true,'send_to_phone'=>false,'expected_revision'=>0]),'Stale settings cannot change delivery permission');
    $queued=call_image_request_test_v1($ctx,'Agent, create an image of a desert sunrise',2);
    call_image_check($queued['image_update']===true&&$calls===0,'An addressed verified caption queues canonical work without provider IO');
    $row=$pdo->query('SELECT * FROM agent_image_generations_v1')->fetch();
    call_image_check(json_decode($row['config_json'],true)['mode']==='call_image','The existing Image Specialist owns the request');
    $assist=vp3_operator_live_assist_row_v1($pdo,$ctx['id']);$receipt=vp3_operator_live_caption_receipt_v1($assist,$ctx['public'],2,'remote_audio','Agent, create an image of a desert sunrise');
    call_image_deny(409,fn()=>vp3_call_image_decide_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],$ctx['participation'],[$receipt],time()+16),'A repeated verified caption cannot admit another image');

    $done=vp3_image_tick_v1($pdo,$owner,$row,static function($url,$body,$key):array{$GLOBALS['calls']++;return image_fixture_response_v1($body['size']);});
    call_image_check($done['status']==='completed'&&$calls===1,'One canonical provider result completes the call image');
    $request=$pdo->query('SELECT * FROM vp3_call_image_requests_v1')->fetch();
    call_image_check($request['delivery_state']==='inbox'&&$request['item_ref']!==null,'Delivery commits the native phone Inbox item');
    call_image_check(str_contains($request['notice'],'I sent it to your phone’s Inbox'),'The conversation confirms actual Inbox delivery');
    $notice=vp3_call_image_notice_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],$ctx['participation'],time());
    call_image_check($notice['state']==='speak'&&$notice['based_on_seq']===-1,'The completion offers protected speech without another caller question');
    $speechCalls=0;$voice=vp3_operator_voice_prepare_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],-1,$notice['text'],$notice['proof'],false,time(),static function($script)use(&$speechCalls):string{$speechCalls++;return str_repeat("\0",64000);},null,$ctx['participation']);
    call_image_check($speechCalls===1&&$voice['state']==='ready','The native consented voice transport synthesizes the exact notice');
    vp3_operator_voice_claim_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],-1,$voice['turn_token'],time(),$ctx['participation']);
    call_image_check(vp3_call_image_notice_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],$ctx['participation'],time())['state']==='wait','A claimed announcement never replays');
    vp3_operator_voice_finish_v1($pdo,$ctx['scope'],$ctx['public'],$ctx['token'],-1,$voice['turn_token'],time());
    if(!is_dir(STONEFELLOW_ROOT))mkdir(STONEFELLOW_ROOT,0700,true);
    session_save_path(STONEFELLOW_ROOT);session_id('call-image-anonymous-'.bin2hex(random_bytes(8)));session_start();
    $_SESSION=['csrf_token'=>'fixture','phone_agent_workspace_key_v1'=>bin2hex(random_bytes(32))];$_COOKIE['vp3_phone_device_v1']=$token;
    $paired=vp3_phone_agent_workspace_scope_v1($pdo,null,$token,$device);
    $opened=vp3_phone_agent_workspace_item_v1($pdo,$paired,$request['item_ref'],null,true);
    call_image_check(!isset($_SESSION['user_id'])&&!empty($paired['paired_access'])&&$opened['item']['source_kind']==='image','The real native phone Inbox opens without an owner login');
    session_write_close();
    $pdo->exec('ALTER TABLE vp3_call_image_requests_v1 RENAME COLUMN notice_claimed TO notice_claimed_missing');
    try{
        call_image_deny(404,fn()=>vp3_phone_agent_workspace_item_v1($pdo,$paired,$request['item_ref'],null,true),'An incomplete image metadata upgrade blocks native phone image access');
        call_image_check(!vp3_call_image_phone_allowed_v1($pdo,$owner,'agent_result',(string)$request['posted_message_id'],$d,vp3_phone_agent_workspace_enrollment_v1($pdo,1,$device),time()),'An incomplete upgrade cannot expose private call notices through the general phone feed');
    }finally{$pdo->exec('ALTER TABLE vp3_call_image_requests_v1 RENAME COLUMN notice_claimed_missing TO notice_claimed');}
    $pdo->prepare('UPDATE vp3_call_image_requests_v1 SET generation_id=? WHERE request_key=?')->execute([agent_event_uuid_v1920(),$request['request_key']]);
    try{call_image_deny(404,fn()=>vp3_phone_agent_workspace_item_v1($pdo,$paired,$request['item_ref'],null,true),'A missing delivery binding cannot turn a call image into a general phone image');}
    finally{$pdo->prepare('UPDATE vp3_call_image_requests_v1 SET generation_id=? WHERE request_key=?')->execute([$row['generation_id'],$request['request_key']]);}
    $e=vp3_phone_agent_workspace_enrollment_v1($pdo,1,$device);
    call_image_check(vp3_call_image_phone_allowed_v1($pdo,$owner,'image',$row['generation_id'],$d,$e,time()),'Only the frozen approved phone grant can open the delivered image');
    call_image_check(!vp3_call_image_phone_allowed_v1($pdo,$owner,'image',$row['generation_id'],['id'=>str_repeat('b',32)],$e,time()),'Another approved phone cannot substitute itself');
    call_image_check(vp3_call_image_plan_v1('Agent, could you please create an image of a blue mountain')!==null,'A direct polite addressed image request is accepted');
    call_image_request_test_v1($ctx,'Agent, create an image of a second desert view',3);
    $extra=$pdo->query('SELECT * FROM agent_image_generations_v1 ORDER BY run_id DESC LIMIT 1')->fetch();
    vp3_image_tick_v1($pdo,$owner,$extra,static function($url,$body,$key):array{$GLOBALS['calls']++;return image_fixture_response_v1($body['size']);});
    call_image_deny(429,fn()=>call_image_request_test_v1($ctx,'Agent, create an image of a third desert view',4),'The two-image call cap rejects a third paid request');
    $pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=0,revision=revision+1 WHERE device_id=?')->execute([$device]);
    call_image_check(!vp3_call_image_phone_allowed_v1($pdo,$owner,'image',$row['generation_id'],$d,$e,time()),'Revocation immediately blocks phone image reads');
    $stableCalls=$calls;$before=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();vp3_call_image_reconcile_v1($pdo,$owner,$row);
    call_image_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$before&&$calls===$stableCalls,'Reconciliation recovery never posts twice or calls a provider again');
    vp3_phone_agent_device_grant_v1($pdo,$owner,$d,['device_id'=>$device,'generation'=>1,'expected_revision'=>(int)vp3_phone_agent_workspace_enrollment_v1($pdo,1,$device)['revision'],'enabled'=>true,'confirmed'=>true,'agent_id'=>7,'notifications_enabled'=>false],time());
    $ctx2=call_image_fixture_v1();call_image_settings_test_v1($ctx2,['enabled'=>true,'send_to_phone'=>true,'expected_revision'=>0]);
    call_image_request_test_v1($ctx2,'Agent, create an image of a watercolor mountain');
    $second=$pdo->query('SELECT * FROM agent_image_generations_v1 ORDER BY run_id DESC LIMIT 1')->fetch();
    $done=vp3_image_tick_v1($pdo,$owner,$second,static function($url,$body,$key)use($pdo,$device):array{
        $GLOBALS['calls']++;$pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=0,revision=revision+1 WHERE device_id=?')->execute([$device]);return image_fixture_response_v1($body['size']);
    });
    $blocked=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=?',[$second['generation_id']])->fetch();
    call_image_check($done['status']==='completed'&&$blocked['delivery_state']==='blocked','Revocation during provider IO keeps the owner image but blocks phone delivery');
    call_image_check(str_contains($blocked['notice'],'couldn’t send')&&!str_contains($blocked['notice'],'I sent'),'The Agent reports failed delivery without a success claim');
    $ctx3=call_image_fixture_v1();call_image_settings_test_v1($ctx3,['enabled'=>true,'send_to_phone'=>false,'expected_revision'=>0]);
    call_image_request_test_v1($ctx3,'Agent, create an image of an orange cactus');
    $third=$pdo->query('SELECT * FROM agent_image_generations_v1 ORDER BY run_id DESC LIMIT 1')->fetch();
    $done=vp3_image_tick_v1($pdo,$owner,$third,static function($url,$body,$key):array{$GLOBALS['calls']++;return image_fixture_response_v1($body['size']);});
    $off=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=?',[$third['generation_id']])->fetch();
    call_image_check($done['status']==='completed'&&$off['delivery_state']==='none'&&str_contains($off['notice'],'Phone sharing was off'),'Canvas completion with phone sharing off says exactly that');
    call_image_check(!vp3_call_image_phone_allowed_v1($pdo,$owner,'image',$third['generation_id'],$d,$e,time()),'The general phone feed cannot discover a call image that was not sent');
    $ctx4=call_image_fixture_v1();call_image_settings_test_v1($ctx4,['enabled'=>true,'send_to_phone'=>false,'expected_revision'=>0]);
    call_image_request_test_v1($ctx4,'Agent, create an image of a garden');
    $fourth=$pdo->query('SELECT * FROM agent_image_generations_v1 ORDER BY run_id DESC LIMIT 1')->fetch();
    vp3_operator_participation_control_v1($pdo,$ctx4['scope'],$ctx4['public'],$ctx4['token'],$ctx4['participation'],true,0,time());
    $beforeCalls=$calls;$done=vp3_image_tick_v1($pdo,$owner,$fourth,static function($url,$body,$key):array{$GLOBALS['calls']++;return image_fixture_response_v1($body['size']);});
    call_image_check($done['status']==='failed'&&$calls===$beforeCalls,'Pausing before dispatch prevents the paid provider request');
    $pdo->exec("INSERT INTO crm_contacts(id,public_id,owner_user_id,name,phone,status) VALUES(2,'22222222-2222-4222-8222-222222222222',1,'Ambiguous caller','+16025550999','active')");
    $call=vp3_call_image_sql_v1($pdo,'SELECT * FROM phone_browser_calls_v1 WHERE id=?',[$ctx2['id']])->fetch();
    call_image_check(vp3_call_image_recipient_v1($pdo,$owner,$call,7,time())===null,'Ambiguous contact matches never choose a phone');
    call_image_deny(403,fn()=>vp3_operator_live_request_v1($pdo,$owner,'POST',['action'=>'images_save','csrf_token'=>'forged','agent_id'=>7,'conversation_id'=>11,'call_id'=>$ctx2['public']],'fixture'),'The actual call image API rejects forged CSRF');
    call_image_deny(422,fn()=>vp3_operator_live_request_v1($pdo,$owner,'POST',['action'=>'images_status','csrf_token'=>'fixture','agent_id'=>7,'conversation_id'=>11,'call_id'=>$ctx2['public'],'token'=>'forged'],'fixture'),'The actual call image API rejects a forged live token');
    echo "$checks call image checks passed.\n";
}finally{if(is_dir(STONEFELLOW_ROOT)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}}
