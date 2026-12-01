<?php
declare(strict_types=1);
// Native Image Specialist queue, actual private PNG, native companion Inbox and read receipt.
// Only image-provider HTTP is replaced. No live carrier, model or push is called.
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-phone-test-image-'.bin2hex(random_bytes(5)));
mkdir(STONEFELLOW_ROOT.'/private',0700,true);
file_put_contents(STONEFELLOW_ROOT.'/private/ai-key.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
require_once dirname(__DIR__).'/includes/ai-settings.php';
require __DIR__.'/fixtures/image-generation-v1.php';
$GLOBALS['imageSettings']['ai_openai_api_key']=ai_encrypt_secret('fixture-image-secret');
$GLOBALS['imageSettings']['ai_openai_enabled']='1';
require_once dirname(__DIR__).'/includes/phone-test-mode-native-v1.php';
function user_has_role(string $role,?array $u=null):bool{return $role==='admin'&&($u['role']??'')==='admin';}
function subscription_entitlement_limit(...$args):int{return 5;}
function image_test_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']=($GLOBALS['checks']??0)+1;echo 'PASS '.$label.PHP_EOL;}
function image_test_transport(string $url,array $body,string $key):array{$GLOBALS['imageTestProviderCalls']=($GLOBALS['imageTestProviderCalls']??0)+1;return image_fixture_response_v1($body['size'],$body['n']);}
$pdo->exec("ALTER TABLE users ADD COLUMN password_hash VARCHAR(255) DEFAULT 'image-owner-password';ALTER TABLE users ADD COLUMN role VARCHAR(32) DEFAULT 'admin';ALTER TABLE users ADD COLUMN display_name VARCHAR(190) DEFAULT 'Test admin';ALTER TABLE chat_conversations ADD COLUMN artist_workspace_id INTEGER NULL;ALTER TABLE chat_conversations ADD COLUMN title VARCHAR(190) DEFAULT 'Phone image test';ALTER TABLE chat_conversations ADD COLUMN updated_at DATETIME");
$pdo->exec("CREATE TABLE phone_cloud_numbers_v100(id INTEGER PRIMARY KEY,provider TEXT,provider_sid TEXT,phone_e164 TEXT,owner_user_id INTEGER,agent_id INTEGER,status TEXT,voice_enabled INTEGER);INSERT INTO phone_cloud_numbers_v100 VALUES(1,'twilio','PNaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','+16025550101',1,7,'ready',1)");
$pdo->exec('CREATE TABLE phone_sms_assignment_migrations_v111(id INTEGER PRIMARY KEY);INSERT INTO phone_sms_assignment_migrations_v111 VALUES(1);CREATE TABLE phone_sms_threads_v110(phone_number_id INTEGER,owner_user_id INTEGER,agent_id INTEGER,contact_e164 VARCHAR(24),UNIQUE(phone_number_id,owner_user_id,agent_id,contact_e164))');
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('ALTER TABLE chat_conversations MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
vp3_phone_workspace_ensure_schema_v1($pdo);vp3_phone_schema_v1($pdo);VP3OperatorOwnerPhoneV1::install($pdo);
$_SESSION=['user_id'=>1,'auth_password_fingerprint'=>hash('sha256','1:image-owner-password')];
$u=$pdo->query('SELECT * FROM users WHERE id=1')->fetch();$u['id']=1;$now=time();
VP3OperatorOwnerPhoneV1::saveNumber($pdo,$u,['phone_e164'=>'+16025550999','expected_revision'=>'0'],$now);
$devices=[];
foreach(['Selected companion','Other companion'] as $name){
    $device=bin2hex(random_bytes(16));$grant=bin2hex(random_bytes(16));$token=vp3_phone_token_v1(random_bytes(32));$hash=vp3_extension_hash_v2000($token);
    $pdo->prepare("INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at) VALUES(?,1,?,?,'owner','approved',1,'off',?,?,?)")->execute([$device,$hash,$name,$now,$now+3600,$now]);
    $pdo->prepare('INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(1,?,?,1,1,1,?)')->execute([$device,bin2hex(random_bytes(16)),$now]);
    $pdo->prepare('INSERT INTO vp3_phone_agent_enrollments_v1(owner_user_id,device_id,grant_id,credential_hash,owner_fingerprint,enabled,revision,selected_agent_id,conversation_id,created_epoch,updated_epoch) VALUES(1,?,?,?,?,1,1,7,11,?,?)')->execute([$device,$grant,$hash,$_SESSION['auth_password_fingerprint'],$now,$now]);
    $pdo->prepare('INSERT INTO vp3_phone_agent_device_grants_v1(owner_user_id,device_id,grant_id,approved_epoch) VALUES(1,?,?,?)')->execute([$device,$grant,$now]);
    $devices[]=['device_id'=>$device,'token'=>$token,'grant'=>$grant];
}
$selected=$devices[0];$phone=vp3_phone_test_owner_number_v1($pdo,1);
$input=['request_id'=>bin2hex(random_bytes(16)),'mode'=>'TEST MODE','confirmed'=>true,'agent_id'=>7,'number_id'=>1,'phone_revision'=>(int)$phone['phone_revision'],'request'=>true,'image'=>true,'device_id'=>$selected['device_id']];
$run=vp3_phone_test_arm_v1($pdo,$u,$input,$now);$id=$run['test_id'];$calls=0;
$adapters=['call'=>static function()use(&$calls){$calls++;return ['provider_sid'=>'CA'.str_repeat('c',32)];},'model'=>static fn()=>['model'=>'blocked','model_route'=>'none','model_reason'=>'route_check_required']];
vp3_phone_test_tick_v1($pdo,$now+30,$adapters);$row=vp3_phone_test_row_v1($pdo,1,$id);$result=json_decode($row['result_json'],true);
image_test_check($calls===1&&$result['image']==='queued'&&$result['model']==='blocked'&&$result['request']==='sent','route failure stays separate from native image queue and companion request');
image_test_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_information_v1')->fetchColumn()===1,'exactly one native confirmation request was saved');
$q=$pdo->prepare('SELECT device_id FROM vp3_phone_information_v1 WHERE exchange_id=?');$q->execute([$id]);image_test_check($q->fetchColumn()===$selected['device_id'],'request is bound to selected companion only');
$generation=vp3_image_row_v1($pdo,$u,$result['generation_id']);$config=json_decode($generation['config_json'],true);
image_test_check($config['count']===1&&$config['quality']==='low'&&!isset($config['mode']),'test creates a new normal Image Specialist job, never an image edit');
$finish=vp3_image_tick_v1($pdo,$u,$generation,'image_test_transport');
image_test_check($finish['status']==='completed'&&$finish['asset']['available']&&$GLOBALS['imageTestProviderCalls']===1,'native worker creates and privately saves one real PNG');
vp3_phone_test_tick_v1($pdo,$now+31,$adapters);vp3_phone_test_tick_v1($pdo,$now+32,$adapters);
$row=vp3_phone_test_row_v1($pdo,1,$id);$view=vp3_phone_test_view_v1($pdo,$row,$now+32);$r=$view['result'];
image_test_check($row['state']==='finished'&&$r['image']==='inbox'&&$r['image_generated_epoch']&&$r['image_saved_epoch']&&$r['image_sent_epoch'],'generated, saved and sent are backed by actual image and Inbox records');
image_test_check($r['image_notification']==='off','Inbox delivery preserves the separate disabled notification preference and explains it');
image_test_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_agent_receipts_v1')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_agent_items_v1')->fetchColumn()===1&&empty($r['image_opened_epoch']),'repeat worker ticks cannot duplicate delivery or claim it was opened');
$item=$pdo->query('SELECT * FROM vp3_phone_agent_items_v1')->fetch();image_test_check($item['source_id']===$generation['generation_id'],'Inbox points to the exact saved generation');
$pdo->prepare('UPDATE vp3_phone_agent_receipts_v1 SET seen_epoch=?,read_epoch=? WHERE owner_user_id=1 AND device_id=? AND grant_id=? AND item_ref=?')->execute([$now+33,$now+34,$selected['device_id'],$selected['grant'],$item['item_ref']]);
$opened=vp3_phone_test_view_v1($pdo,$row,$now+35);image_test_check($opened['result']['image_opened_epoch']===$now+34,'only the native selected-device read receipt proves opened');
// A second explicit grant can queue an image, but withdrawing Inbox prevents delivery.
$pdo->exec('DELETE FROM vp3_phone_test_runs_v1');$input['request_id']=bin2hex(random_bytes(16));$input['request']=false;
$id=vp3_phone_test_arm_v1($pdo,$u,$input,$now+180)['test_id'];vp3_phone_test_tick_v1($pdo,$now+210,$adapters);$row=vp3_phone_test_row_v1($pdo,1,$id);$r=json_decode($row['result_json'],true);
$generation=vp3_image_row_v1($pdo,$u,$r['generation_id']);vp3_image_tick_v1($pdo,$u,$generation,'image_test_transport');
$pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=0,revision=revision+1 WHERE device_id=?')->execute([$selected['device_id']]);
vp3_phone_test_tick_v1($pdo,$now+211,$adapters);$view=vp3_phone_test_view_v1($pdo,vp3_phone_test_row_v1($pdo,1,$id),$now+212);
image_test_check($view['result']['image']==='blocked'&&$view['result']['image_saved_epoch']&&!isset($view['result']['image_sent_epoch'])&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_agent_receipts_v1')->fetchColumn()===1,'withdrawn Inbox permission preserves saved image proof and blocks a new delivery');
require __DIR__.'/fixtures/phone-test-mode-image-notifications-v1.php';
echo 'PHONE_TEST_MODE_IMAGE_V1=PASS ('.$GLOBALS['checks'].' checks)'.PHP_EOL;
// Remove only this fixture's private generated files.
if(is_dir(STONEFELLOW_ROOT)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir(STONEFELLOW_ROOT);}
