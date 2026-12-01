<?php
declare(strict_types=1);
// Real Phone schema and native scope helpers from phone-browser-workspace-v1.
// Only the network/paid edges are injected; the worker, clock and receipts are native.
require_once dirname(__DIR__,2).'/includes/phone-test-mode-native-v1.php';
function user_has_role(string $role,array $user):bool{return ($user['role']??'')===$role;}
function test_reject(callable $work,string $label):void{try{$work();}catch(Throwable $e){if($e instanceof PDOException||$e instanceof Error)throw $e;c(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);}
$pdo->exec("ALTER TABLE users ADD COLUMN password_hash VARCHAR(100) NOT NULL DEFAULT 'fixture-password';ALTER TABLE users ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'member';UPDATE users SET role='admin' WHERE id=1");
$pdo->exec('ALTER TABLE chat_conversations ADD COLUMN artist_workspace_id INTEGER NULL');
VP3OperatorOwnerPhoneV1::install($pdo);$u=user();$u['id']=1;
$_SESSION=['user_id'=>1,'auth_password_fingerprint'=>hash('sha256','1:fixture-password')];
$now=time();VP3OperatorOwnerPhoneV1::saveNumber($pdo,$u,['phone_e164'=>'+16025550999','expected_revision'=>'0'],$now);
$phone=vp3_phone_test_owner_number_v1($pdo,1);$make=fn()=>['request_id'=>bin2hex(random_bytes(16)),'mode'=>'TEST MODE','confirmed'=>true,'agent_id'=>7,'number_id'=>1,'phone_revision'=>(int)$phone['phone_revision'],'request'=>false,'image'=>false];
c(vp3_phone_test_ready_v1($pdo),'explicit Phone upgrade installs additive TEST MODE tables');vp3_phone_test_install_v1($pdo);
test_reject(fn()=>vp3_phone_test_user_v1($pdo,2),'non-admin cannot execute TEST MODE');
$input=$make();test_reject(fn()=>vp3_phone_test_arm_v1($pdo,$u,array_replace($input,['confirmed'=>false]),$now),'one-shot test requires explicit confirmation');
test_reject(fn()=>vp3_phone_test_arm_v1($pdo,$u,array_replace($input,['number_id'=>2]),$now),'a foreign assigned caller line cannot be used');
test_reject(fn()=>vp3_phone_test_arm_v1($pdo,$u,array_replace($input,['phone_revision'=>0]),$now),'reviewed saved admin number revision is required');
$a=str_repeat('a',32);$b=str_repeat('b',32);
vp3_phone_test_tab_v1($pdo,1,['tab_id'=>$a,'sequence'=>1,'closed'=>false],$now);
vp3_phone_test_tab_v1($pdo,1,['tab_id'=>$b,'sequence'=>1,'closed'=>false],$now);
$run=vp3_phone_test_arm_v1($pdo,$u,$input,$now);$id=$run['test_id'];
c(vp3_phone_test_arm_v1($pdo,$u,$input,$now)['test_id']===$id&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_test_runs_v1')->fetchColumn()===1,'lost arm response reuses exact one-shot test');
test_reject(fn()=>vp3_phone_test_arm_v1($pdo,$u,array_replace($input,['request'=>true]),$now),'changed arm retry is rejected');
test_reject(fn()=>vp3_phone_test_arm_v1($pdo,$u,$make(),$now),'only one active/recent test per admin');
$calls=0;$models=0;$edges=['call'=>static function()use(&$calls){$calls++;return ['provider_sid'=>'CA'.str_repeat('c',32)];},'model'=>static function()use(&$models){$models++;return ['model'=>'completed','model_route'=>'cloud','model_text'=>'Private model check.'];}];
vp3_phone_test_tick_v1($pdo,$now+1,$edges);c($calls===0,'workspace heartbeats and worker checks do not call while tabs are open');
vp3_phone_test_tab_v1($pdo,1,['tab_id'=>$a,'sequence'=>2,'closed'=>true],$now+2);
vp3_phone_test_tick_v1($pdo,$now+33,$edges);c($calls===0,'closing one of two tabs does not start the test');
vp3_phone_test_tab_v1($pdo,1,['tab_id'=>$b,'sequence'=>3,'closed'=>true],$now+34);
vp3_phone_test_tab_v1($pdo,1,['tab_id'=>$b,'sequence'=>2,'closed'=>false],$now+35);
vp3_phone_test_tick_v1($pdo,$now+63,$edges);$row=vp3_phone_test_row_v1($pdo,1,$id);
c($calls===0&&$row['state']==='countdown'&&(int)$row['due_epoch']===$now+64,'all tabs closed starts 30 seconds; reordered old heartbeat cannot reopen');
vp3_phone_test_tab_v1($pdo,1,['tab_id'=>$a,'sequence'=>3,'closed'=>false],$now+63);
c(vp3_phone_test_row_v1($pdo,1,$id)['state']==='waiting_tabs','reopening a workspace tab resets pending countdown');
vp3_phone_test_tick_v1($pdo,$now+64,$edges);c($calls===0,'the old deadline no longer dispatches');
vp3_phone_test_tab_v1($pdo,1,['tab_id'=>$a,'sequence'=>4,'closed'=>true],$now+65);
vp3_phone_test_tick_v1($pdo,$now+94,$edges);c($calls===0,'no early call at 29 seconds');
vp3_phone_test_tick_v1($pdo,$now+95,$edges);vp3_phone_test_tick_v1($pdo,$now+96,$edges);
$row=vp3_phone_test_row_v1($pdo,1,$id);$view=vp3_phone_test_view_v1($pdo,$row,$now+96);
c($calls===1&&$models===1&&$row['state']==='finished','real worker dispatches exactly once at last close plus 30 seconds');
c($view['result']['call']==='submitted'&&$view['result']['model']==='completed'&&!isset($view['result']['model_text'],$view['result']['provider_sid']),'call submission and model check are separate and public report omits private fields');
$form=['AccountSid'=>setting('phone_twilio_account_sid'),'CallSid'=>'CA'.str_repeat('c',32),'To'=>'+16025550999','From'=>'+16025550101'];
$sig=fn($event,$f)=>vp3_phone_sms_twilio_signature_v110(vp3_phone_test_callback_url_v1($id,$event),$f,'carrier-auth-token-fixture');
test_reject(fn()=>vp3_phone_test_callback_v1($pdo,$id,'answer',$form,'invalid',$now+97),'unsigned carrier callback cannot claim success');
c(vp3_phone_test_callback_v1($pdo,$id,'answer',$form,$sig('answer',$form),$now+97),'signed exact carrier answer records answered call');
$wrong=array_replace($form,['To'=>'+16025550000']);test_reject(fn()=>vp3_phone_test_callback_v1($pdo,$id,'answer',$wrong,$sig('answer',$wrong),$now+97),'even a signed callback cannot change recipient');
$wrong=array_replace($form,['CallSid'=>'CA'.str_repeat('d',32)]);test_reject(fn()=>vp3_phone_test_callback_v1($pdo,$id,'answer',$wrong,$sig('answer',$wrong),$now+97),'another carrier call SID cannot replace this test');
$done=$form+['CallStatus'=>'completed'];vp3_phone_test_callback_v1($pdo,$id,'status',$done,$sig('status',$done),$now+98);
c(!vp3_phone_test_callback_v1($pdo,$id,'answer',$form,$sig('answer',$form),$now+99)&&json_decode(vp3_phone_test_row_v1($pdo,1,$id)['result_json'],true)['call']==='completed','late answer callback cannot regress terminal call state');
// Reset only test records, leaving the native saved phone/assignments intact.
$pdo->exec('DELETE FROM vp3_phone_test_runs_v1;DELETE FROM vp3_phone_test_tabs_v1');
vp3_phone_test_tab_v1($pdo,1,['tab_id'=>$a,'sequence'=>1,'closed'=>false],$now);
$input=$make();$id=vp3_phone_test_arm_v1($pdo,$u,$input,$now)['test_id'];
vp3_phone_test_tick_v1($pdo,$now+124,$edges);c($calls===1,'crashed browser waits for 95-second lease and 30-second delay');
vp3_phone_test_tick_v1($pdo,$now+125,['call'=>static function()use(&$calls){$calls++;throw new RuntimeException('Lost carrier acknowledgement');},'model'=>$edges['model']]);
vp3_phone_test_tick_v1($pdo,$now+126,$edges);$r=json_decode(vp3_phone_test_row_v1($pdo,1,$id)['result_json'],true);
c($calls===2&&$r['call']==='uncertain'&&$r['model']==='completed','lost carrier acknowledgement never redials and does not block model result');
$pdo->exec('DELETE FROM vp3_phone_test_runs_v1;DELETE FROM vp3_phone_test_tabs_v1');
$id=vp3_phone_test_arm_v1($pdo,$u,$make(),$now)['test_id'];$pdo->exec('UPDATE users SET role=\'member\' WHERE id=1');vp3_phone_test_tick_v1($pdo,$now+30,$edges);
c($calls===2&&vp3_phone_test_row_v1($pdo,1,$id)['state']==='failed','revoked admin role blocks a previously armed call');
$pdo->exec("UPDATE users SET role='admin' WHERE id=1;DELETE FROM vp3_phone_test_runs_v1");
$id=vp3_phone_test_arm_v1($pdo,$u,$make(),$now)['test_id'];vp3_phone_test_tick_v1($pdo,$now+901,$edges);
c($calls===2&&vp3_phone_test_row_v1($pdo,1,$id)['state']==='expired','expired one-shot test cannot later dial');
require __DIR__.'/phone-test-mode-conversation-v1.php';
echo 'PHONE_TEST_MODE_V1=PASS ('.$checks.' checks)'.PHP_EOL;
