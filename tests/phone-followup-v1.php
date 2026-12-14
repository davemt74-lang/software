<?php
declare(strict_types=1);
// Exercise a real pairing, private Chat, delivery pipeline and recovery ledger.
$root=sys_get_temp_dir().'/vp3-phone-followup-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);
define('STONEFELLOW_ROOT',$root);$key=random_bytes(32);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode($key),true).';');
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__).'/includes/paired-phone-agent-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';

function url(string $path):string{return '/vp3'.$path;}
$server=null;$schema=null;$file=null;$configured=(string)getenv('VP3_TEST_MYSQL_DSN');
if($configured!==''){
    $serverDsn=preg_replace('/(?:^mysql:|;)dbname=[^;]*(?:;|$)/',str_starts_with(substr($configured,6),'dbname=')?'mysql:':';',$configured);
    $server=ppd_connect($serverDsn);$schema='vp3_phone_followup_test_'.bin2hex(random_bytes(8));$server->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$dsn=rtrim($serverDsn,';').';dbname='.$schema;
}else{$file=tempnam(sys_get_temp_dir(),'vp3_phone_notice_');$dsn='sqlite:'.$file;}
try{
    $GLOBALS['ppd_db']=$pdo=ppd_connect($dsn);ppd_schema($pdo);vp3_phone_push_delivery_install_v1($pdo);$now=time();$admin=['role'=>'admin'];
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$o=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $seq=$mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec('ALTER TABLE users ADD COLUMN password_hash VARCHAR(190) NULL');
    $pdo->exec("CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED,user_agent_id BIGINT UNSIGNED NULL,artist_workspace_id BIGINT UNSIGNED NULL,title VARCHAR(190),updated_at DATETIME)".$o);
    $pdo->exec("INSERT INTO chat_conversations VALUES(8,1,NULL,NULL,'Phone',CURRENT_TIMESTAMP),(9,2,NULL,NULL,'Other',CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE chat_messages(id $seq,conversation_id BIGINT UNSIGNED,user_id INT UNSIGNED,role VARCHAR(32),message TEXT,context_json TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)".$o);

    vp3_phone_chat_schema_v1($pdo);vp3_paired_phone_schema_v1($pdo,$o);
    vp3_phone_push_configure_v1($pdo,$admin,true,$now,$key);
    vp3_phone_push_delivery_configure_v1($pdo,$admin,['enabled'=>true,'subject'=>'mailto:fixture@example.com','revision'=>1],$now,$key);
    vp3_main_feed_install_v1($pdo);
    vp3_phone_assist_install_v1($pdo,$o);
    $pdo->exec("ALTER TABLE chat_conversations ADD COLUMN is_shared SMALLINT DEFAULT 0");
    $pdo->exec("INSERT INTO chat_conversations(id,user_id,title) VALUES(10,1,'Other private Chat')");
    $a=ppd_make($pdo,1,'Dave');$id=$a['device']['id'];
    ppd_subscribe($pdo,$a,$now,$key);
    $heartbeat=static fn($t)=>vp3_phone_push_delivery_heartbeat_v1($pdo,$t,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);

    $heartbeat($now);vp3_followup_install_v1($pdo);
    ppd_check(vp3_followup_ready_v1($pdo),'upgrade is repeatable');
    $profile=bin2hex(random_bytes(16));$exchange=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(?,?,?,1,1,1,?)',[1,$id,$profile,$now]);
    $scope=['device_id'=>$id,'generation'=>$a['device']['generation'],'profile_id'=>$profile,'profile_revision'=>1];
    $create=fn($ref,$kind='photo_request')=>vp3_phone_information_owner_v1($pdo,1,'information_create',$scope+[
        'exchange_id'=>$ref,'kind'=>$kind,'message'=>'Private fixture request']);
    $progress=static function($ref)use($pdo,$id){
        $info=vp3_phone_information_owner_v1($pdo,1,'information_list',['device_id'=>$id,'with_progress'=>true])['information'];
        return array_column($info['items'],'progress','exchange_id')[$ref];
    };
    $ask=static function($question,$cid=8)use($pdo){
        $plan=vp3_phone_chat_plan_v1($question);
        ppd_check(($plan['action']??'')==='followup','recognized '.$question);
        return vp3_phone_transaction_v1($pdo,static function()use($pdo,$question,$plan,$cid){
            $answer=vp3_phone_chat_execute_v1($pdo,1,0,$cid,$plan,bin2hex(random_bytes(32)));
            if($answer[1]!=='followup')return ['answer'=>$answer[0],'actions'=>[]];
            return vp3_phone_chat_store_v1($pdo,1,0,$cid,$question,$answer[0],$answer[1],null,null,$answer['device_id']);
        });
    };
    $deliver=static function()use($pdo,$key){
        $payloads=[];
        $sender=static function($s,$v,$payload)use(&$payloads){$payloads[]=json_decode($payload,true);return ppd_accepted();};
        $at=time();vp3_phone_push_delivery_run_v1($pdo,4,'vp3_phone_push_source_current_v1',$sender,$at,$key,static fn()=>$at);
        return $payloads;
    };
    $create($exchange);$create($exchange);
    $sent=$progress($exchange);
    ppd_check($sent['sent']&&!$sent['displayed']&&!$sent['can_remind']&&$sent['delivery']==='queued','queued once with no false display or duplicate reminder');
    $post=$ask('Did Dave get my photo request?');
    ppd_check($post['answer']===$exchange,'only the scoped reference is stored');
    $view=fn()=>vp3_followup_result_v1($pdo,$post);
    $payloads=$deliver();
    ppd_check(count($payloads)===1&&$deliver()===[],'one dispatch across retry');
    ppd_check(str_contains($view()['answer'],'Display is unconfirmed'),'provider acceptance is distinct');
    $sent=$payloads[0];$ref=$sent['event_ref'];$t=time();
    $receipt=['event_ref'=>$ref,'kind'=>'displayed','preview_result'=>'activity','observed_epoch'=>$t,
        'receipt_proof'=>hash_hmac('sha256',"vp3-receipt-v1:$ref:displayed:activity:$t",hash('sha256',$sent['receipt_token'],true))];
    ppd_reject(404,fn()=>vp3_phone_push_delivery_receipt_v1($pdo,['observed_epoch'=>$t+1]+$receipt,$t+30),'no change to signed display time');
    ppd_reject(404,fn()=>vp3_phone_push_delivery_receipt_v1($pdo,['event_ref'=>bin2hex(random_bytes(16))]+$receipt,$t+30),'no cross-request proof');
    ppd_check(vp3_phone_push_delivery_receipt_v1($pdo,$receipt,$t+30)['ok'],'deferred display accepted');
    ppd_check(vp3_phone_push_delivery_receipt_v1($pdo,$receipt,$t+31)['ok']&&$progress($exchange)['displayed']===$t,'retry preserves observation time');
    ppd_check(!$progress($exchange)['opened']&&str_contains($view()['answer'],'Opening is unconfirmed'),'display never implies a tap');
    $open=vp3_phone_device_v1($pdo,$a['token'],'push_resolve',['device_id'=>$id,'event_ref'=>$ref]);
    ppd_check($open['target']===['tab'=>'requests','exchange_id'=>$exchange]&&$progress($exchange)['opened']>0,'tap opens exactly this request');
    ppd_check(array_column($view()['actions'],'label')===['View request','Send reminder','Cancel request'],'explicit controls for pending request');
    ppd_check(!str_contains(json_encode($view()),'Private fixture request'),'no private content in status');
    $act=fn($action,$fields)=>vp3_phone_device_v1($pdo,$a['token'],'information_'.$action,$scope+$fields);
    $act('accept',['exchange_id'=>$exchange,'version'=>1]);
    ppd_check($progress($exchange)['accepted']&&!$progress($exchange)['completed'],'acceptance precedes submission');
    $photo=['exchange_id'=>$exchange,'version'=>2,'share_confirmed'=>true,
        'file_base64'=>'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jN5sAAAAASUVORK5CYII='];
    $act('attach_file',$photo);$act('attach_file',$photo);
    $done=$progress($exchange);
    foreach(['sent','displayed','opened','accepted','responded','completed'] as $keyName)ppd_check($done[$keyName]>0,'confirmed '.$keyName);
    ppd_check(str_contains($view()['answer'],'Photo submitted')&&count($view()['actions'])===1,'original status now shows completion');
    ppd_check($deliver()===[],'receipt and upload never enqueue another wake');
    ppd_check((int)$pdo->query("SELECT version FROM vp3_phone_information_v1")->fetchColumn()===3,'one completion despite retry');
    $another=bin2hex(random_bytes(16));$create($another);
    ppd_check(str_contains($ask('Did Dave see my photo request?')['answer'],'Which request?'),'disambiguate multiple matches');
    ppd_check(str_contains($ask('Has Dave opened the photo request?',10)['answer'],'No matching'),'no cross-thread details');
    $matched=$ask('Check request #'.substr($another,0,8));
    ppd_check($matched['answer']===$another,'specific ID maps to a single request');
    $inline=['agent_id'=>0,'conversation_id'=>8,'device_id'=>$id,'exchange_id'=>$another,'message_id'=>$matched['assistant_message_id'],
        'version'=>1,'operation'=>'remind','confirmed'=>true];
    ppd_reject(403,fn()=>vp3_followup_action_v1($pdo,1,['exchange_id'=>$exchange]+$inline),'no swapping references');
    ppd_reject(409,fn()=>vp3_followup_action_v1($pdo,1,$inline),'no reminder while queued');
    $deliver();
    vp3_followup_action_v1($pdo,1,$inline);vp3_followup_action_v1($pdo,1,$inline);
    ppd_check(!$progress($another)['can_remind']&&count($deliver())===1,'one manually confirmed reminder with original request');
    ppd_reject(409,fn()=>vp3_followup_action_v1($pdo,1,['version'=>2]+$inline),'no repeated manual reminders');
    vp3_followup_action_v1($pdo,1,['version'=>2,'operation'=>'cancel']+$inline);
    ppd_check($progress($another)['state']==='canceled','cancel from verified turn');
    $stuck=bin2hex(random_bytes(16));$create($stuck,'question');
    $delivery=fn($age)=>vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET state='failed',last_code='provider_rejected',updated_epoch=?,available_epoch=? WHERE source_id=?",[$now-$age,$now-$age,$stuck]);
    $delivery(1);
    $scan=static function()use($pdo,$now){
        $pdo->exec('UPDATE vp3_phone_assistance_v1 SET next_scan=0');
        return vp3_phone_assist_scan_v1($pdo,$now,1,0,8);
    };
    ppd_check(!$scan(),'no premature generic failure alert');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET created_epoch=? WHERE exchange_id=?',[$now-420,$stuck]);$delivery(360);
    $alerts=$scan();
    ppd_check(count($alerts)===1&&$alerts[0]['conversation_id']===8&&str_contains($alerts[0]['speech'],'rejected'),'one actionable Main Feed escalation');
    ppd_check(!$scan(),'repeat scans stay quiet');
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM chat_conversations")->fetchColumn()===3,'no new conversations');
    $act('decline',['exchange_id'=>$stuck,'version'=>1]);
    $alert=$pdo->query("SELECT * FROM vp3_phone_chat_turns_v1 WHERE map_link='followalert'")->fetch();
    ppd_check(str_contains(vp3_followup_result_v1($pdo,$alert)['answer'],'Declined'),'original alert reflects resolution');
    $snooze=bin2hex(random_bytes(16));$create($snooze,'question');
    $act('remind',['exchange_id'=>$snooze,'version'=>1,'remind_epoch'=>time()+3600]);
    ppd_check(!$progress($snooze)['can_remind'],'holder scheduled reminder has priority');
    ppd_disable($pdo,$a,time(),$key);
    $off=bin2hex(random_bytes(16));$create($off,'task');
    ppd_check(!$progress($off)['can_remind']&&!$deliver(),'notifications Off prevents both initial alert and reminder');
    $pdo->exec("UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=0");
    ppd_check($view()['actions']===[]&&!str_contains($view()['answer'],'Dave'),'withdrawn grants clear saved answers');
    echo 'PASS Phone follow-through '.$GLOBALS['ppd_checks'].' checks on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
}finally{
    unset($GLOBALS['ppd_db']);$pdo=null;if($server&&$schema)$server->exec('DROP DATABASE `'.$schema.'`');if($file)@unlink($file);
    unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);
}
