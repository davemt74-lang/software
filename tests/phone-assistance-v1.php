<?php
declare(strict_types=1);
// Exercise a real pairing, private Chat, delivery pipeline and recovery ledger.
$root=sys_get_temp_dir().'/vp3-phone-assistance-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);
define('STONEFELLOW_ROOT',$root);$key=random_bytes(32);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode($key),true).';');
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__).'/includes/paired-phone-agent-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';

function url(string $path):string{return '/vp3'.$path;}
$server=null;$schema=null;$file=null;$configured=(string)getenv('VP3_TEST_MYSQL_DSN');
if($configured!==''){
    $serverDsn=preg_replace('/(?:^mysql:|;)dbname=[^;]*(?:;|$)/',str_starts_with(substr($configured,6),'dbname=')?'mysql:':';',$configured);
    $server=ppd_connect($serverDsn);$schema='vp3_phone_assist_test_'.bin2hex(random_bytes(8));$server->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$dsn=rtrim($serverDsn,';').';dbname='.$schema;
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
    $heartbeat($now-720);
    $ask=static function($text,$cid=8)use($pdo){
        $plan=vp3_phone_chat_plan_v1($text);
        if(($plan['action']??null)!=='phone_assist')throw new RuntimeException('No phone route for '.$text);
        return vp3_phone_transaction_v1($pdo,static function()use($pdo,$plan,$cid){
            vp3_phone_account_v1($pdo,1,true);
            return vp3_phone_assist_chat_v1($pdo,1,0,$cid,$plan);
        });
    };
    $read=static fn($fields=[])=>vp3_phone_assist_owner_v1($pdo,1,['device_id'=>$id]+$fields);
    $scan=static fn()=>vp3_phone_assist_scan_v1($pdo,time());
    $due=static fn()=>$pdo->exec('UPDATE vp3_phone_assistance_v1 SET next_scan=0');
    $holder=static fn($health,$check=null)=>vp3_phone_device_v1($pdo,$a['token'],'status',['device_id'=>$id,'health'=>$health,'health_check'=>$check]);
    $diagnosis=$ask("Why am I not getting notifications on Dave's phone?");
    ppd_check($diagnosis['device_id']===$id&&str_contains($diagnosis[0],'12 minutes ago')&&str_contains($diagnosis[0],'Delivery is unconfirmed'),'named question identifies overdue worker with elapsed time and unconfirmed delivery');
    ppd_check($ask('Why aren’t notifications working on Dave’s phone?')[0]===$diagnosis[0],'smart quotes and contractions');
    ppd_check($ask('Why is Dave’s phone not getting notifications?')['device_id']===$id,'natural possessive question');
    ppd_check(str_contains($ask('What’s wrong with my phone?')[0],'Connected.'),'general troubleshooting');
    ppd_check($ask("Why won't my iPhone connect?")['device_id']===$id&&$ask("Why can't I get notifications on Dave's phone?")['device_id']===$id,'voice connection and push questions');
    ppd_check(vp3_phone_chat_plan_v1('Show connected phones')['action']==='list'&&vp3_phone_chat_plan_v1('Check phone status')['action']==='status','existing roster and location commands retain their meaning');
    ppd_check(!vp3_phone_assist_plan_v1('Open my camera')&&!vp3_phone_assist_plan_v1('Check my inbox')&&!vp3_phone_assist_plan_v1('Send a notification to Dave'),'does not reinterpret other actions');
    ppd_check(count(vp3_phone_assist_actions_v1($id,true))===4&&count(vp3_phone_assist_actions_v1('invalid',true))===1,'scoped actions');
    ppd_check(!$pdo->query('SELECT count(*) FROM vp3_phone_push_outbox_v1')->fetchColumn(),'health questions never send');
    ppd_check(!vp3_phone_assist_scan_v1($pdo,$now,1,0,10),'no alerts posted in another conversation');
    ppd_check(!$scan(),'overdue worker remains diagnostic only');
    // Reproduce a pre-upgrade notice. Its private action must still work, but its recovery is silent.
    $legacy=vp3_phone_transaction_v1($pdo,static function()use($pdo,$id,$diagnosis){
        vp3_phone_account_v1($pdo,1,true);
        $ledger=json_decode($pdo->query('SELECT ledger_json FROM vp3_phone_assistance_v1')->fetchColumn(),true);
        $ledger[0]['reported']=true;
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_assistance_v1 SET ledger_json=? WHERE device_id=?',[json_encode($ledger),$id]);
        return vp3_phone_chat_store_v1($pdo,1,0,8,'',$diagnosis[0],'healthpush',null,null,$id);
    });
    $due();
    ppd_check(!$scan()&&count($read()['history'])===1,'same failure is silent across sweeps');
    ppd_check(!$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE message LIKE '%Dave%'")->fetchColumn(),'generic Chat history stays content free');
    $scope=['message_id'=>$legacy['assistant_message_id'],'agent_id'=>0,'conversation_id'=>8];
    ppd_check($read($scope)['device_id']===$id,'exact private action can inspect its phone');
    ppd_reject(403,fn()=>$read(['conversation_id'=>10]+$scope),'another thread cannot claim the action');
    ppd_reject(404,fn()=>vp3_phone_assist_owner_v1($pdo,2,['device_id'=>$id]),'other owner denied');
    $pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=8');
    ppd_reject(403,fn()=>$ask('Check phone health'),'no shared Chat troubleshooting');
    ppd_reject(403,fn()=>$read($scope),'history action disabled if conversation becomes shared');
    $pdo->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=8');
    $heartbeat(time());
    $verified=$read();
    ppd_check($verified['history'][0]['state']==='verified'&&$verified['can_test']&&str_contains($verified['summary'],'Delivery is unconfirmed'),'worker recovery does not imply display');
    ppd_check(!$scan(),'legacy recovery stays in history after a manual check');
    $challenge=$read(['recheck'=>true])['check_id'];
    ppd_check(strlen($challenge)===32&&$read(['recheck'=>true])['check_id']===$challenge,'rechecks coalesce');
    $sample=['chat'=>'timeout','inbox'=>'server','requests'=>'access','camera'=>'frozen','notifications'=>'permission','secret'=>'private content'];
    ppd_check($holder($sample,str_repeat('f',32))['health_check']===$challenge&&!$read()['checked'],'unrelated poll cannot complete recheck');
    $holder($sample,$challenge);
    ppd_check($read()['checked']>0&&count($read()['history'])===6,'fresh checks can still report failures');
    foreach(['camera'=>'frozen','chat'=>'timed out','inbox'=>'unexpected','requests'=>'permissions','notifications'=>'permission'] as $topic=>$reason){
        ppd_check(str_contains($ask('Check '.$topic.' on Dave')[0],$reason),'evidence for '.$topic);
    }
    ppd_check(!str_contains($pdo->query('SELECT sample_json FROM vp3_phone_assistance_v1')->fetchColumn(),'secret'),'unknown holder data discarded');
    $pdo->exec('UPDATE vp3_phone_assistance_v1 SET sample_epoch=sample_epoch-100');
    ppd_check($read()['history'][0]['state']==='unverified'&&!str_contains($read()['summary'],'frozen'),'stale evidence cannot verify recovery or diagnose a current freeze');
    $holder(array_fill_keys(array_keys($sample),'ok'));
    ppd_check(array_unique(array_column($read()['history'],'state'))===['verified'],'only a fresh successful reading resolves each feature');
    $r=$read();
    $request=['device_id'=>$id,'subscription_revision'=>$r['subscription_revision'],'config_revision'=>$r['config_revision'],'confirmed'=>true,'request_id'=>bin2hex(random_bytes(16))];
    $send=static fn()=>vp3_phone_notification_owner_v1($pdo,1,'push_test_owner',$request,time(),$key)['test'];
    $event=$send()['event_ref'];$ref=['event_ref'=>$event];
    ppd_check($send()['event_ref']===$event&&$read($ref)['test']==='queued','one test across lost-response retries');
    $update=static fn($sql)=>vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_outbox_v1 SET '.$sql.' WHERE event_ref=?',[$event]);
    $update("state='accepted',provider_accepted_epoch=$now");
    ppd_check($read($ref)['test']==='accepted'&&str_contains($read()['summary'],'unconfirmed'),'provider acceptance is distinct from display');
    $update("preview_result='display_failed'");
    ppd_check($read($ref)['test']==='display'&&$read()['history'][0]['state']==='open','display failure is actionable');
    $update("preview_result='',client_observed_epoch=$now");
    $observed=$read($ref);
    ppd_check($observed['test']==='shown'&&$observed['history'][0]['state']==='unverified'
        &&str_contains($observed['summary'],'Display on the phone is unconfirmed.')&&!str_contains($observed['summary'],'displayed'),
        'a fulfilled browser request cannot verify phone display or recovery');
    $update('opened_epoch='.(time()-3600));
    ppd_check($read($ref)['history'][0]['state']==='unverified','older open cannot verify a newer incident');
    $update('opened_epoch='.time());
    ppd_check($read($ref)['test']==='opened'&&$read()['history'][0]['state']==='verified','fresh open is distinct from browser acceptance');
    ppd_check($read(['event_ref'=>str_repeat('a',32)])['test']===null,'different test cannot verify this one');
    ppd_check(!preg_match('/credential_hash|web\.push|receipt_token|latitude|longitude|private content/',json_encode($read())),'no secret, payload or location projection');
    ppd_check(str_contains($ask('Show connection incident history for Dave')[0],'verified'),'incident history available by voice or text');
    // Replay repeated five-minute gaps, including a scan just ahead of each
    // heartbeat. Keep the health history, without filling Chat or hiding faults.
    $clock=time()+3700;
    $poll=static function(int $at)use($pdo,$due):array{
        $due();
        return vp3_phone_assist_scan_v1($pdo,$at);
    };
    $before=(int)$pdo->query('SELECT count(*) FROM chat_messages')->fetchColumn();
    for($cycle=0;$cycle<12;$cycle++){
        $heartbeat($clock);
        ppd_check(!$poll($clock),'a silent gap has no recovery post');
        $clock+=300;
        ppd_check(vp3_phone_push_delivery_status_v1($pdo,$clock)['state']==='worker_unavailable'&&!$poll($clock),
            'a five-minute heartbeat gap remains visible in health only');
    }
    $heartbeat($clock);
    ppd_check(!$poll($clock)&&!$poll($clock+599)&&(int)$pdo->query('SELECT count(*) FROM chat_messages')->fetchColumn()===$before,
        'no Main Feed churn over twelve slow cycles');
    ppd_check(!$poll($clock+600)&&!$poll($clock+601),'sustained heartbeat gaps stay in the health panel');
    $heartbeat($clock+610);
    ppd_check(!$poll($clock+610)&&!$poll($clock+611),'silent recovery after a sustained gap');
    ppd_check(!$poll($clock+1210),'no repeating alerts when the same worker flaps');
    vp3_phone_push_delivery_heartbeat_v1($pdo,$clock+1211,['runtime'=>PHP_VERSION,'transport_ready'=>false,'code'=>'worker_failed']);
    $transport=$poll($clock+1211);
    ppd_check(count($transport)===1 && !str_contains($transport[0]['speech'],'opened') && !str_contains($transport[0]['speech'],'displayed'),
        'a real transport failure is immediate and has no unrelated receipt');
    $pdo->exec("UPDATE vp3_phone_push_delivery_config_v1 SET worker_epoch=0 WHERE id=1");
    $heartbeat(time());
    ppd_disable($pdo,$a,time(),$key);
    ppd_check(!$read()['can_test']&&str_contains($read()['summary'],'Off')&&$read($ref)['test']===null,'single Off switch respected even for old events');
    $b=ppd_make($pdo,1,'Second');
    ppd_check(str_contains($ask('Check phone health')[0],'Which phone')&&$ask('Check phone health for #'.substr($id,0,8))['device_id']===$id,'multiple devices require selection');
    ppd_check(!isset($ask('Check phone health for unknown')['device_id']),'unknown exact phone never falls back');
    $pdo->exec('DELETE FROM chat_conversations WHERE user_id=1');
    $holder(['chat'=>'timeout']);$due();$scan();
    ppd_check(!$pdo->query('SELECT COUNT(*) FROM chat_conversations WHERE user_id=1')->fetchColumn(),'no background conversation creation');
    vp3_phone_owner_v1($pdo,1,'revoke',['device_id'=>$id,'generation'=>$a['device']['generation'],'request_id'=>bin2hex(random_bytes(16))]);
    ppd_reject(403,fn()=>$read(),'revoked pairing cannot be queried');
    ppd_check(!vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_assistance_v1 WHERE device_id=?',[$id])->fetchColumn(),'revocation clears scoped observations');
    echo 'PASS Phone assistance '.$GLOBALS['ppd_checks'].' checks on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
}finally{
    unset($GLOBALS['ppd_db']);$pdo=null;if($server&&$schema)$server->exec('DROP DATABASE `'.$schema.'`');if($file)@unlink($file);
    unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);
}
