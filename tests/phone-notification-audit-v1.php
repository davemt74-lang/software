<?php
declare(strict_types=1);
// Uses the actual native owner/holder APIs, outbox, receipt, notification writer and source hooks.
$root=sys_get_temp_dir().'/vp3-notification-audit-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);
define('STONEFELLOW_ROOT',$root);$key=random_bytes(32);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode($key),true).';');
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__).'/includes/paired-phone-agent-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';
require_once dirname(__DIR__).'/includes/notifications.php';
function url(string $path):string{return '/vp3'.$path;}
$server=null;$schema=null;$file=null;$configured=(string)getenv('VP3_TEST_MYSQL_DSN');
if($configured!==''){
    $serverDsn=preg_replace('/(?:^mysql:|;)dbname=[^;]*(?:;|$)/',str_starts_with(substr($configured,6),'dbname=')?'mysql:':';',$configured);
    $server=ppd_connect($serverDsn);$schema='vp3_phone_notice_test_'.bin2hex(random_bytes(8));$server->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$dsn=rtrim($serverDsn,';').';dbname='.$schema;
}else{$file=tempnam(sys_get_temp_dir(),'vp3_phone_notice_');$dsn='sqlite:'.$file;}
try{
    $GLOBALS['ppd_db']=$pdo=ppd_connect($dsn);ppd_schema($pdo);vp3_phone_push_delivery_install_v1($pdo);$now=time();$admin=['role'=>'admin'];
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$o=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $seq=$mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec('ALTER TABLE users ADD COLUMN password_hash VARCHAR(190) NULL');
    $pdo->exec("CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED,user_agent_id BIGINT UNSIGNED NULL,artist_workspace_id BIGINT UNSIGNED NULL,title VARCHAR(190),updated_at DATETIME)".$o);
    $pdo->exec("INSERT INTO chat_conversations VALUES(8,1,NULL,NULL,'Phone',CURRENT_TIMESTAMP),(9,2,NULL,NULL,'Other',CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE chat_messages(id $seq,conversation_id BIGINT UNSIGNED,user_id INT UNSIGNED,role VARCHAR(32),message TEXT,context_json TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)".$o);
    $pdo->exec("CREATE TABLE notifications(id $seq,user_id INT UNSIGNED,type VARCHAR(50),title VARCHAR(190),body TEXT,target_url VARCHAR(500),source_type VARCHAR(80),source_id BIGINT UNSIGNED,is_read SMALLINT NOT NULL DEFAULT 0,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)".$o);
    vp3_phone_chat_schema_v1($pdo);vp3_paired_phone_schema_v1($pdo,$o);
    vp3_phone_push_configure_v1($pdo,$admin,true,$now,$key);
    vp3_phone_push_delivery_configure_v1($pdo,$admin,['enabled'=>true,'subject'=>'mailto:fixture@example.com','revision'=>1],$now,$key);
    vp3_phone_push_delivery_heartbeat_v1($pdo,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
    $pending=static function(string $name,int $owner=1)use($pdo):array{
        $invite=vp3_phone_owner_v1($pdo,$owner,'invite',['request_id'=>bin2hex(random_bytes(16))])['invite'];
        return vp3_phone_device_v1($pdo,'','claim',['invite'=>$invite,'name'=>$name,'claim_key'=>bin2hex(random_bytes(32))]);
    };
    $approve=static function(array $p,string $rid)use($pdo):array{return vp3_phone_owner_v1($pdo,(int)ppd_row($pdo,$p)['owner_user_id'],'approve',['request_id'=>$rid,'device_id'=>$p['device']['id'],'generation'=>$p['device']['generation'],'role'=>'guest','allow_location'=>false]);};
    $a=$pending('Phone A');$id=$a['device']['id'];$d=ppd_row($pdo,$a);
    ppd_check($a['device']['push']['default_enabled']&&$a['device']['push']['pending_approval'],'new Connect response defaults notifications On before approval');
    ppd_subscribe($pdo,$a,$now,$key);
    ppd_check(vp3_phone_push_view_v1($pdo,$d,$now,true,$key)['state']==='registered','pending phone enrolls its own push endpoint');
    ppd_reject(403,fn()=>vp3_phone_device_v1($pdo,$a['token'],'push_test',['device_id'=>$id,'subscription_revision'=>1,'confirmed'=>true,'request_id'=>bin2hex(random_bytes(16))]),'pending enrollment grants no test or private delivery');
    $rid=bin2hex(random_bytes(16));$approve($a,$rid);$approve($a,$rid);
    $events=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='approval'")->fetchAll();
    ppd_check(count($events)===1&&$events[0]['device_id']===$id,'native duplicate approval queues one originating-phone alert while phone is backgrounded');
    $payloads=[];$send=static function($sub,$vapid,$payload)use(&$payloads){$payloads[]=json_decode($payload,true);return ppd_accepted();};
    $dispatchNow=time()+1;vp3_phone_push_delivery_run_v1($pdo,3,'vp3_phone_push_source_current_v1',$send,$dispatchNow,$key,static fn()=>$dispatchNow);
    $a['device']=$approve($a,$rid)['device'];$d=ppd_row($pdo,$a);
    ppd_check(array_keys($payloads[0])===['v','event_ref','receipt_token'],'approval provider payload is opaque and content-free');
    $open=vp3_phone_device_v1($pdo,$a['token'],'push_resolve',['device_id'=>$id,'event_ref'=>$events[0]['event_ref']]);
    ppd_check($open['target']===['tab'=>'info'],'approval tap opens current approved connection after native authority checks');
    $b=$pending('Phone B');$approve($b,bin2hex(random_bytes(16)));$b['device']=vp3_phone_device_v1($pdo,$b['token'],'status',[])['device'];
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='approval'")->fetchColumn()===1,'approval commits without fabricating delivery when subscription is missing');
    $now=time();ppd_subscribe($pdo,$b,$now,$key);
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='approval'")->fetchColumn()===2,'registration after approval reconciles the same durable approval');
    ppd_check(vp3_phone_notification_reconcile_v1($pdo,$now,$key)===0,'worker reconciliation does not repeat existing approvals');
    ppd_disable($pdo,$b,$now,$key);$bd=ppd_row($pdo,$b);
    ppd_check(!vp3_phone_notification_preference_v1($pdo,$bd)['enabled'],'explicit Off remains saved independently of provider subscription');
    $off=vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_notification_switch_v1($pdo,$bd,
        ['device_id'=>$bd['id'],'subscription_revision'=>(int)vp3_phone_push_row_v1($pdo,$bd)['revision']],$now));
    $bd=ppd_row($pdo,$b);
    ppd_check($off['push']['single_switch']&&!$off['push']['default_enabled'],'adopting the single switch keeps a saved Off');
    ppd_reject(409,fn()=>vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_push_holder_v1($pdo,$bd,'push_register',
        ['device_id'=>$bd['id'],'confirmed'=>true,'subscription_revision'=>$off['push']['revision']],$now,$key)),
        'a legacy register request cannot bypass a saved Off on an upgraded phone');
    $current=vp3_phone_push_view_v1($pdo,$bd,$now,true,$key);
    ppd_reject(409,fn()=>vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_push_holder_v1($pdo,$bd,'push_register',['automatic'=>true,'device_id'=>$bd['id'],'subscription_revision'=>$current['revision'],'confirmed'=>true,'key_id'=>$current['key_id'],'subscription'=>[]],$now,$key)),'stale automatic registration cannot override explicit Off');
    $s=vp3_phone_notification_owner_v1($pdo,1,'push_status',['device_id'=>$id],$now,$key);
    $req=['device_id'=>$id,'subscription_revision'=>$s['subscription_revision'],'config_revision'=>$s['delivery']['revision'],'confirmed'=>true,'request_id'=>bin2hex(random_bytes(16))];
    $test=vp3_phone_notification_owner_v1($pdo,1,'push_test_owner',$req,$now,$key)['test'];
    $repeat=vp3_phone_notification_owner_v1($pdo,1,'push_test_owner',$req,$now+1,$key)['test'];
    ppd_check($test['event_ref']===$repeat['event_ref'],'owner lost reply/repeated click reuses one native test event');
    ppd_reject(409,fn()=>vp3_phone_notification_owner_v1($pdo,1,'push_test_owner',array_replace($req,['config_revision'=>1]),$now,$key),'owner test requires exact sender revision');
    ppd_reject(404,fn()=>vp3_phone_notification_owner_v1($pdo,2,'push_status',['device_id'=>$id],$now,$key),'other owner cannot read selected phone history');
    $row=vp3_phone_push_delivery_claim_v1($pdo,$now,'vp3_phone_push_source_current_v1',$key);
    // B's canceled approval cannot be claimed; this is the explicit owner test.
    $h=vp3_phone_notification_history_v1($pdo,$d,$now);
    ppd_check(in_array('attempting',array_column($h['items'],'stage'),true),'history distinguishes claimed/sending attempts from queued work');
    vp3_phone_push_delivery_prepare_v1($pdo,$row,$now,'vp3_phone_push_source_current_v1',$key);
    vp3_phone_push_delivery_finish_v1($pdo,$row,ppd_accepted(),$now,$key);
    $h=vp3_phone_notification_history_v1($pdo,$d,$now);
    $entry=array_values(array_filter($h['items'],fn($r)=>$r['event_ref']===$test['event_ref']))[0];
    ppd_check($entry['stage']==='accepted'&&$entry['reason']===''&&$entry['client_observed_epoch']===0,'service acceptance remains display-unconfirmed with no invented failure');
    ppd_disable($pdo,$a,$now+1,$key);$after=vp3_phone_notification_owner_v1($pdo,1,'push_status',['device_id'=>$id],$now+1,$key);
    ppd_check(count($after['history']['items'])===2,'owner history survives explicit Off and subscription revision changes');
    $expiredHistory=vp3_phone_notification_history_v1($pdo,$d,$now+601);
    ppd_check(count(array_filter($expiredHistory['items'],fn($r)=>$r['event_ref']===$test['event_ref']&&$r['stage']==='expired'))===1,'history marks the elapsed test window even while a notification worker is down');
    ppd_check(!str_contains(json_encode($after),'web.push.apple.com')&&!str_contains(json_encode($after),'credential_hash'),'history and health contain no endpoints or subscription credentials');
    ppd_check(!vp3_phone_notification_preference_v1($pdo,$d)['approval_ref'],'explicit Off prevents delayed old approval from replaying after re-enable');
    require_once dirname(__DIR__).'/includes/main-feed-push-worker-v1.php';
    vp3_main_feed_install_v1($pdo);
    $_SESSION=['user_id'=>1,'auth_password_fingerprint'=>hash('sha256','1:')];
    $browser=['endpoint'=>'https://web.push.apple.com/Qowner_'.bin2hex(random_bytes(16)),'expirationTime'=>null,
        'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
    $ownerControl=static fn(array $params)=>vp3_main_push_control_v1($pdo,['id'=>1],$params,$now);
    $browserId=['endpoint_hash'=>hash('sha256',$browser['endpoint'])];
    $subscribed=$ownerControl($browserId+['action'=>'enable','subscription'=>$browser,'key_id'=>$ownerControl(['action'=>'status'])['key_id']]);
    $ownerRow=$pdo->query('SELECT * FROM vp3_main_push_v1')->fetch(PDO::FETCH_ASSOC);
    ppd_check($subscribed['subscribed']&&empty($ownerRow['allow_preview']),'owner Main Feed enrollment is independent of Phone enrollment');
    // Owner response/stream notices use the actual notifications writer and remain one Chat path.
    $receiver=ppd_make($pdo,1,'Owner receiving PWA');ppd_subscribe($pdo,$receiver,$now,$key);$rd=ppd_row($pdo,$receiver);$grant=bin2hex(random_bytes(16));
    $beforeGrant=$ownerControl($browserId+['action'=>'status'])['routes'];
    ppd_check($beforeGrant['authorized']===0&&$beforeGrant['registered']>0,
        'a paired Chat subscription alone cannot receive private agent activity');
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_agent_enrollments_v1(owner_user_id,device_id,grant_id,credential_hash,owner_fingerprint,enabled,revision,selected_agent_id,conversation_id,notifications_enabled,notifications_since_epoch,created_epoch,updated_epoch) VALUES(?,?,?,?,?,1,1,0,8,1,?,?,?)',[1,$rd['id'],$grant,$rd['token_hash'],hash('sha256','1:'),$now,$now,$now]);
    // Another recipient's earlier Inbox approval can become stale without any change to the sender.
    $oldReceiver=ppd_make($pdo,1,'Old receiving phone');ppd_subscribe($pdo,$oldReceiver,$now,$key);$stale=ppd_row($pdo,$oldReceiver);
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_agent_enrollments_v1(owner_user_id,device_id,grant_id,credential_hash,owner_fingerprint,enabled,revision,selected_agent_id,conversation_id,notifications_enabled,notifications_since_epoch,created_epoch,updated_epoch) VALUES(?,?,?,?,?,1,1,0,8,1,?,?,?)',
        [1,$stale['id'],bin2hex(random_bytes(16)),$stale['token_hash'],hash('sha256','1:old-password'),$now,$now,$now]);
    vp3_paired_phone_bind_v1($pdo,$id,1,0,8);$chat=['device_id'=>$id,'request_id'=>'11223344-5566-4aaa-8bbb-ccccccccccc1','message'=>'Private response'];
    vp3_paired_phone_chat_v1($pdo,$a['token'],'chat_send',$chat);vp3_paired_phone_chat_v1($pdo,$a['token'],'chat_send',$chat);
    $history=vp3_paired_phone_chat_v1($pdo,$a['token'],'chat_status',['device_id'=>$id]);
    require_once dirname(__DIR__).'/includes/main-feed-push-worker-v1.php';
    ppd_check(vp3_phone_push_inbox_sender_v1($pdo,$rd,'Unrelated default')===vp3_phone_agent_workspace_agent_v1($pdo,1,0)['name'],
        'system agent alerts use the selected agent name even when the account default differs');
    $health=$ownerControl($browserId+['action'=>'status'])['routes'];
    ppd_check($health['authorized']===1&&$health['renew']===1&&!str_contains(json_encode($health),$grant),
        'route health separates a valid owner grant from a stale phone without exporting identifiers');
    ppd_check($health['owner_phones']===2&&$health['companions']['phones']===2&&$health['companions']['renew']===0
        &&$health['companions']['registered']===0&&$health['companions']['authorized']===0,
        'owner Inbox audit counts do not send the owner to paired phone permissions');
    $marker=$pdo->query('SELECT * FROM chat_messages WHERE conversation_id=8 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $caption=static fn(array $m)=>vp3_main_push_caption_v1($pdo,['id'=>1],['agent_id'=>0,'conversation_id'=>8],$m,$now);
    ppd_check($caption($marker)==='Your paired phone sent a message.'&&$caption(array_replace($marker,['id'=>998877]))===null,
        'Main Feed notifies only for the original paired message and never echoes the owner reply');
    $preview=vp3_main_push_caption_v1($pdo,['id'=>1],['agent_id'=>0,'conversation_id'=>8],$marker,$now,true);
    ppd_check(str_contains($preview,'Private response')&&str_contains($preview,'Phone A'),'only opted-in owner receives verified phone and first line');
    ppd_check(!vp3_main_next_native_v2($pdo,$ownerRow,$now),'paired Chat is not echoed through the bell queue');
    ppd_check(count($history['turns'])===1&&$history['turns'][0]['request_id']===$chat['request_id'],'stale receiving grant cannot roll back Chat or hide its history');
    ppd_check(!(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE device_id=?',[$stale['id']])->fetchColumn(),'no push to the stale recipient');
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE type IN ('phone_response','connected_phone_activity')")->fetchColumn()===1,'verified phone response creates one native owner notification across retries');
    $notices=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_notice'")->fetchAll();
    ppd_check(count($notices)===1&&$notices[0]['device_id']===$rd['id'],'owner PWA route uses explicit owner receiving grant, not shared account or owner role');
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn()===0,'native owner notification adds no competing Chat announcement');
    $ref=$notices[0]['source_id'];$target=vp3_phone_notification_owner_v1($pdo,1,'push_notice',['notice_ref'=>$ref],$now,$key);
    ppd_check(str_contains($target['target_url'],'chat.php?')&&str_contains($target['target_url'],'conversation_id=8'),'private owner tap resolves its original Chat');
    ppd_reject(404,fn()=>vp3_phone_notification_owner_v1($pdo,2,'push_notice',['notice_ref'=>$ref],$now,$key),'owner tap never crosses account boundary');
    require_once dirname(__DIR__).'/includes/agent-owner-decisions-v6.php';
    $scopeV6=[1,0,8,str_repeat('a',32)];
    $phoneV6=static function()use($pdo,$scopeV6,$now,$marker){
        $ids=vp3_owner_paired_v6($pdo,$scopeV6,$now);
        return vp3_owner_channels_v6($pdo,$scopeV6,$ids,$ids)[$marker['id']]??[];
    };
    ppd_check(count($phoneV6()['phone_push']??[])===1&&!$phoneV6()['main_push'],
        'exact paired turn shows the companion grant independently of Main Feed push');
    $source=vp3_phone_push_delivery_event_source_v1($notices[0]);
    ppd_check(vp3_phone_push_source_current_v1($pdo,$rd,$source,$now),'current owner grant validates owner alert');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_agent_enrollments_v1 SET notifications_enabled=0 WHERE device_id=?',[$rd['id']]);
    ppd_check($phoneV6()['phone_push']===[],'owner review reflects a revoked recipient grant');
    ppd_check(!vp3_phone_push_source_current_v1($pdo,$rd,$source,$now),'withdrawn owner receiving grant fences a queued owner alert');
    $session=vp3_phone_camera_owner_v1($pdo,1,0,8,'request',['device_id'=>$id])['camera'];
    vp3_phone_camera_holder_v1($pdo,$a['token'],'start',['session_id'=>$session['session_id']]);
    vp3_phone_camera_holder_v1($pdo,$a['token'],'status',['session_id'=>$session['session_id'],'heartbeat'=>true]);
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE type='phone_stream'")->fetchColumn()===1,'native stream start notifies once while heartbeats do not notify');
    [$streamItem,$streamAlert]=vp3_main_next_native_v2($pdo,$ownerRow,$now);
    ppd_check(isset($streamAlert['phone'])&&str_contains($streamAlert['body'],'started streaming')
        &&!str_contains($streamAlert['body'],'Phone A'),'stream reaches the owner with a private caption and exact reference');
    vp3_main_pending_remove_v2($pdo,$streamItem);
    $events=vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_camera_events_v1($pdo,1,0,8));
    $again=vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_camera_events_v1($pdo,1,0,8));
    ppd_check(count($events)===1&&$again===[],'existing stream Chat announcement source remains single and claimable');
    vp3_phone_camera_holder_v1($pdo,$a['token'],'stop',['session_id'=>$session['session_id']]);
    vp3_phone_camera_holder_v1($pdo,$a['token'],'stop',['session_id'=>$session['session_id']]);
    $history=vp3_phone_sql_v1($pdo,"SELECT m.message,t.map_link FROM chat_messages m JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=m.id WHERE t.conversation_id=8 ORDER BY m.id",[])->fetchAll(PDO::FETCH_ASSOC);
    ppd_check(array_column($history,'map_link')===['camera_live',''] && array_unique(array_column($history,'message'))===['Private phone tracking update.'],'holder records two private history turns even without Chat polling');
    $updates=vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_camera_chat_updates_v1($pdo,1,0,8));
    ppd_check(count($updates)===1&&str_contains($updates[0]['speech'],'sharing ended'),'stop delivery reuses its saved turn');
    $pending=['id'=>$session['session_id'],'device_id'=>$id,'device_name'=>'Camera','state'=>'stopped','started_at'=>$now,'announced_start'=>0,'announced_stop'=>0];
    $events=vp3_phone_camera_receipts_due_v1($pending);
    ppd_check(array_column($events,'event')===['started','stopped']&&!$events[0]['live'],'short streams awaiting recovery retain both transitions without a stale preview');
    if(in_array('--recovery',$argv,true)){
        require __DIR__.'/fixtures/alert-recovery-audit-v4.php';
        echo 'PASS Alert recovery audit: '.$GLOBALS['ppd_checks'].' checks; driver='.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
        return;
    }
    require __DIR__.'/fixtures/owner-alerts-v3.php';
    // Information responses use their committed version, preserving the original Chat projection.
    $profile=bin2hex(random_bytes(16));$exchange=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(?,?,?,1,1,1,?)',[1,$id,$profile,$now]);
    $info=['device_id'=>$id,'generation'=>$d['generation'],'profile_id'=>$profile,'profile_revision'=>1,'exchange_id'=>$exchange,'kind'=>'question','message'=>'Question'];
    vp3_phone_information_owner_v1($pdo,1,'information_create',$info);
    $response=['device_id'=>$id,'generation'=>$d['generation'],'profile_id'=>$profile,'profile_revision'=>1,'exchange_id'=>$exchange,'version'=>1];
    vp3_phone_device_v1($pdo,$a['token'],'information_accept',$response);vp3_phone_device_v1($pdo,$a['token'],'information_accept',$response);
    $response['version']=2;$response['response']='Private answer';
    vp3_phone_device_v1($pdo,$a['token'],'information_reply',$response);vp3_phone_device_v1($pdo,$a['token'],'information_reply',$response);
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE type IN ('phone_response','connected_phone_activity')")->fetchColumn()===3,'accepted and completed native response versions notify once each across lost-response retries');
    $posted=vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_information_announcements_v1($pdo,1,0,8,true));
    $postedAgain=vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_information_announcements_v1($pdo,1,0,8,true));
    ppd_check(count($posted)===1&&$postedAgain===[],'existing information Chat path announces the latest verified response once');
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE type IN ('phone_response','connected_phone_activity')")->fetchColumn()===3&&(bool)vp3_phone_sql_v1($pdo,"SELECT 1 FROM notifications WHERE user_id=1 AND type='connected_phone_activity' AND source_type='phone_chat' AND source_id=?",[$posted[0]['message_id']])->fetchColumn(),'information projection reuses the saved owner notice instead of inserting another');
    $queue=$pdo->query("SELECT * FROM vp3_main_pending_v2 WHERE kind='phone_response' ORDER BY CAST(source_ref AS UNSIGNED)")->fetchAll(PDO::FETCH_ASSOC);
    ppd_check(count($queue)===2,'accepted and answered requests each have exactly one Main Feed owner event');
    $answered=vp3_main_native_v2($pdo,$ownerRow,$queue[1],$now);
    $tap=vp3_phone_notification_owner_v1($pdo,1,'push_notice',['notice_ref'=>$answered['phone']],$now,$key);
    ppd_check($tap['response_receipt']['exchange_id']===$exchange&&$tap['response_receipt']['answer']==='Private answer'
        &&!str_contains(json_encode($answered),'Private answer'),'owner tap opens this reply while keeping the answer private');
    ppd_reject(404,fn()=>vp3_phone_notification_owner_v1($pdo,2,'push_notice',['notice_ref'=>$answered['phone']],$now,$key),'another account cannot open the Main Feed response');
    $before=(int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    try{vp3_phone_transaction_v1($pdo,function()use($pdo,$id,$now){vp3_phone_owner_activity_notice_v1($pdo,1,$id,'response','rollback-probe','phone-tracking.php?device_id='.$id,$now);throw new RuntimeException('Intentional source rollback');});}catch(RuntimeException){}
    ppd_check((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===$before,'owner notification and ledger roll back with a failed primary source');
    // Authentication change or source deletion withdraws a previously valid owner route.
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_agent_enrollments_v1 SET notifications_enabled=1 WHERE device_id=?',[$rd['id']]);
    $pdo->exec("UPDATE users SET password_hash='changed' WHERE id=1");
    ppd_check(!vp3_phone_push_source_current_v1($pdo,$rd,$source,$now),'password change invalidates an owner receiving grant before send');
    $pdo->exec('UPDATE users SET password_hash=NULL WHERE id=1');
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_paired_phone_turns_v1 WHERE user_message_id=?',[(int)substr($pdo->query("SELECT source_ref FROM vp3_phone_owner_notices_v1 WHERE notice_ref=".$pdo->quote($ref))->fetchColumn(),5)]);
    ppd_check(!vp3_phone_push_source_current_v1($pdo,$rd,$source,$now),'deleting the native response withdraws its owner notification source');
    // Native accepted editor receipt: editor need not be open. In-flight chunks are excluded.
    $pdo->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(8,1,'assistant','Private submitted media','{}')");$receipt=(int)$pdo->lastInsertId();
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_media_submissions_v1(id,owner_user_id,device_id,asset_id,receipt_id,generation,agent_id,conversation_id,signature,total_bytes,hashes,expires_at) VALUES(?,?,?,?,?,1,0,8,?,0,?,?)',[bin2hex(random_bytes(16)),1,$id,14,$receipt,str_repeat('a',64),'[]',$now+3600]);
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_media_submissions_v1(id,owner_user_id,device_id,asset_id,receipt_id,generation,agent_id,conversation_id,signature,total_bytes,hashes,expires_at) VALUES(?,?,?,?,?,1,0,8,?,0,?,?)',[bin2hex(random_bytes(16)),1,$id,null,null,str_repeat('b',64),'[]',$now+3600]);
    vp3_phone_notification_reconcile_v1($pdo,$now,$key);vp3_phone_notification_reconcile_v1($pdo,$now,$key);
    ppd_check((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE type='phone_editor'")->fetchColumn()===1,'closed-editor accepted submission produces one notice; uploading and replay produce none');
    ppd_check(str_contains($pdo->query("SELECT target_url FROM notifications WHERE type='phone_editor'")->fetchColumn(),'video-editor.php?asset=14'),'editor notice targets accepted private asset');
    ppd_check(vp3_phone_notification_history_v1($pdo,$d,$now+31*86400)['items']===[],'history has a defined 30-day projection window');
    $editorItem=$pdo->query("SELECT * FROM vp3_main_pending_v2 WHERE kind='phone_editor'")->fetch(PDO::FETCH_ASSOC);
    $editor=vp3_main_native_v2($pdo,$ownerRow,$editorItem,time());
    $editorLink=vp3_phone_notification_owner_v1($pdo,1,'push_notice',['notice_ref'=>$editor['phone']],time(),$key);
    ppd_check(str_contains($editorLink['target_url'],'video-editor.php?asset=14'),'Main Feed editor opens the accepted asset only');
    $photoId=bin2hex(random_bytes(16));
    $photo=array_replace($info,['exchange_id'=>$photoId,'kind'=>'photo_request','message'=>'Private image request']);
    vp3_phone_information_owner_v1($pdo,1,'information_create',$photo);
    $photoInput=array_diff_key($photo,['kind'=>1,'message'=>1]);
    vp3_phone_device_v1($pdo,$a['token'],'information_accept',$photoInput+['version'=>1]);
    $png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jN5sAAAAASUVORK5CYII=';
    for($attempt=0;$attempt<2;$attempt++)vp3_phone_device_v1($pdo,$a['token'],'information_attach_file',
        $photoInput+['version'=>2,'share_confirmed'=>true,'file_base64'=>$png]);
    $photoQueue=vp3_phone_sql_v1($pdo,"SELECT p.* FROM vp3_main_pending_v2 p JOIN vp3_phone_owner_notices_v1 n
        ON p.source_ref=CAST(n.id AS CHAR) AND p.kind='phone_response'
        WHERE n.owner_user_id=1 AND n.device_id=? AND n.source_ref=?",[$id,$photoId.':3'])->fetchAll(PDO::FETCH_ASSOC);
    ppd_check(count($photoQueue)===1,'repeated photo submission queues one Main Feed completion');
    $photoAlert=vp3_main_native_v2($pdo,array_replace($ownerRow,['allow_preview'=>1]),$photoQueue[0],time());
    $opened=vp3_phone_notification_owner_v1($pdo,1,'push_notice',['notice_ref'=>$photoAlert['phone']],time(),$key);
    ppd_check($photoAlert['body']==='Phone A submitted a photo.'&&$opened['response_receipt']['exchange_id']===$photoId
        &&$opened['response_receipt']['attachment']['mime']==='image/png','photo alert identifies the right phone, opens the exact response and excludes image data');
    require __DIR__.'/fixtures/phone-request-receipts-v1.php';
    // A partial additive migration must remain visible and reads must not repair it.
    $pdo->exec('DROP TABLE vp3_phone_owner_notices_v1');
    ppd_check(!vp3_phone_notification_ready_v1($pdo),'partial notification upgrade does not report readiness');
    ppd_check(!vp3_phone_notification_preference_v1($pdo,$d)['enabled'],'missing migration fails automatic consent closed');
    vp3_phone_notification_install_v1($pdo,$o);
    ppd_check(vp3_phone_notification_ready_v1($pdo)&&!vp3_phone_notification_preference_v1($pdo,$d)['enabled'],'explicit installer repairs missing table and preserves saved Off');
    echo 'PASS Phone notification audit: '.$GLOBALS['ppd_checks'].' checks; driver='.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
}finally{
    unset($GLOBALS['ppd_db']);$pdo=null;if($server&&$schema)$server->exec('DROP DATABASE `'.$schema.'`');if($file)@unlink($file);
    unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);
}
