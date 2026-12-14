<?php
declare(strict_types=1);
// Exercise a real pairing, private Chat, delivery pipeline and recovery ledger.
$root=sys_get_temp_dir().'/vp3-phone-reply-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);
define('STONEFELLOW_ROOT',$root);$key=random_bytes(32);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode($key),true).';');
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__).'/includes/paired-phone-agent-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';

function url(string $path):string{return '/vp3'.$path;}
$server=null;$schema=null;$file=null;$configured=(string)getenv('VP3_TEST_MYSQL_DSN');
if($configured!==''){
    $serverDsn=preg_replace('/(?:^mysql:|;)dbname=[^;]*(?:;|$)/',str_starts_with(substr($configured,6),'dbname=')?'mysql:':';',$configured);
    $server=ppd_connect($serverDsn);$schema='vp3_phone_reply_test_'.bin2hex(random_bytes(8));$server->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$dsn=rtrim($serverDsn,';').';dbname='.$schema;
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
    $act=fn($action,$fields)=>vp3_phone_device_v1($pdo,$a['token'],'information_'.$action,$fields+$scope)['information'];
    $count=fn($table)=>(int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    $parts=fn()=>$count('vp3_phone_reply_parts_v1');
    $files=fn()=>$count('vp3_phone_information_files_v1');
    $delivery=fn()=>$count('vp3_phone_push_outbox_v1');
    $accept=static function($ref,$kind='photo_request')use($create,$act){
        $create($ref,$kind);$act('accept',['exchange_id'=>$ref,'version'=>1]);
    };
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
    // A valid ancillary PNG chunk supplies incompressible test bytes across three commits.
    $payload='vp3 '.random_bytes(2*VP3_PHONE_REPLY_PART_V1);
    $chunk='vpAg'.$payload;
    $image=substr($png,0,-12).pack('N',strlen($payload)).$chunk.pack('N',crc32($chunk)).substr($png,-12);
    $desc=fn($ref,$data)=>['exchange_id'=>$ref,'version'=>2,'total_bytes'=>strlen($data),'digest'=>hash('sha256',$data)];
    $piece=static function($ref,$data,$index)use($desc){
        $raw=substr($data,$index*VP3_PHONE_REPLY_PART_V1,VP3_PHONE_REPLY_PART_V1);
        return $desc($ref,$data)+['offset'=>$index*VP3_PHONE_REPLY_PART_V1,'part_digest'=>hash('sha256',$raw),'chunk'=>base64_encode($raw),'share_confirmed'=>true];
    };
    // Model a Phase 6 installation with a live pairing and an outstanding request.
    $create($exchange);
    $pending=fn()=>vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_information_v1 WHERE owner_user_id=1 AND device_id=? AND exchange_id=?',[$id,$exchange])->fetch();
    $beforeUpgrade=$pending();
    $pdo->exec('DROP TABLE vp3_phone_reply_reviews_v1');
    ppd_check(!vp3_phone_file_ready_v1($pdo),'Database Upgrade detects missing photo permissions table');
    $pdo->exec('DROP TABLE vp3_phone_reply_parts_v1');
    ppd_check(vp3_phone_file_storage_ready_v1($pdo)&&!vp3_phone_file_ready_v1($pdo),'Phase 6 storage alone does not pass the upgrade check');
    vp3_phone_schema_v1($pdo);
    ppd_check(vp3_phone_file_ready_v1($pdo),'Database Upgrade installs both reply tables');
    $pdo->exec('DROP TABLE vp3_phone_reply_parts_v1');
    ppd_check(!vp3_phone_file_ready_v1($pdo),'Database Upgrade detects missing upload table');
    vp3_phone_schema_v1($pdo);vp3_phone_schema_v1($pdo);
    ppd_check(vp3_phone_file_ready_v1($pdo)&&$pending()===$beforeUpgrade,'repeat upgrade preserves the pending request unchanged');
    $act('accept',['exchange_id'=>$exchange,'version'=>1]);
    ppd_check($pending()['state']==='accepted','same phone can accept with existing pairing and permissions');
    $first=$piece($exchange,$image,0);$second=$piece($exchange,$image,1);$last=$piece($exchange,$image,2);
    $check=$desc($exchange,$image);
    ppd_check($act('verify',$check)['transfer']['offset']===0,'empty staging reports zero');
    ppd_reject(403,fn()=>$act('chunk',['share_confirmed'=>false]+$first),'explicit share required');
    ppd_reject(403,fn()=>$act('chunk',['device_id'=>str_repeat('1',32)]+$first),'no cross-phone write');
    ppd_reject(409,fn()=>$act('chunk',['profile_revision'=>2]+$first),'stale consent cannot upload');
    ppd_reject(409,fn()=>$act('chunk',['version'=>1]+$first),'stale version cannot upload');
    ppd_reject(422,fn()=>$act('chunk',['total_bytes'=>2097153]+$first),'bounded upload');
    ppd_reject(422,fn()=>$act('chunk',['offset'=>1]+$first),'aligned offsets only');
    ppd_reject(409,fn()=>$act('chunk',$second),'cannot skip first part');
    ppd_reject(422,fn()=>$act('chunk',['chunk'=>'?']+$first),'invalid encoding');
    ppd_reject(422,fn()=>$act('chunk',['part_digest'=>str_repeat('0',64)]+$first),'altered part rejected');
    $act('chunk',$first);
    ppd_reject(409,fn()=>$act('discard',$check),'staged discard requires explicit approval');
    ppd_reject(409,fn()=>$act('discard',['confirmed'=>true,'digest'=>str_repeat('f',64)]+$check),'staged discard checks identity');
    ppd_check($act('discard',['confirmed'=>true]+$check)['transfer']['state']==='discarded'&&$parts()===0,'discard removes unfinished bytes');
    $one=$act('chunk',$first)['transfer'];
    ppd_check($one['offset']===VP3_PHONE_REPLY_PART_V1&&$one['state']==='ready','commit first part');
    ppd_check($act('chunk',$first)['transfer']===$one&&$parts()===1,'lost part acknowledgment does not duplicate bytes');
    ppd_check($act('verify',$check)['transfer']===$one,'resume exact offset');
    $other=str_repeat('A',strlen($image));
    ppd_reject(409,fn()=>$act('chunk',['digest'=>$first['digest']]+$piece($exchange,$other,0)),'same index cannot be replaced with different bytes');
    ppd_reject(409,fn()=>$act('chunk',$piece($exchange,$other,0)),'cannot replace without confirmation');
    ppd_check($act('verify',$desc($exchange,$other))['transfer']['state']==='replace','changed selection reported');
    ppd_check($parts()===1&&$files()===0&&vp3_reply_publish_v1($pdo,time())===0,'unfinished data remains private');
    ppd_reject(404,fn()=>vp3_phone_information_owner_v1($pdo,1,'information_download',$scope+['exchange_id'=>$exchange,'version'=>2]),'owner cannot retrieve partial upload');
    $act('chunk',$second);
    ppd_check($act('verify',$check)['transfer']['offset']===2*VP3_PHONE_REPLY_PART_V1,'two committed parts');
    ppd_reject(409,fn()=>$act('chunk',['digest'=>$first['digest']]+$piece($exchange,$other,2)),'whole-file hash enforced');
    ppd_check($parts()===2&&$files()===0,'bad final chunk rolls back cleanly');
    $done=$act('chunk',['allow_analysis'=>true]+$last)['transfer'];
    ppd_check($done['state']==='complete'&&$parts()===0&&$files()===1,'single completion and no residual staging');
    ppd_check($act('verify',$check)['transfer']===$done&&$act('chunk',$last)['transfer']===$done,'lost final reply reconciles');
    ppd_reject(409,fn()=>$act('verify',$desc($exchange,$other)),'mismatched completion never confirmed');
    ppd_reject(409,fn()=>$act('discard',['confirmed'=>true]+$check),'local discard never removes an accepted file');
    ppd_check($files()===1&&$delivery()===1,'one file and one original request push');
    ppd_check(vp3_phone_information_announcements_v1($pdo,1,0,10,false)===[],'unrelated private chat sees nothing');
    ppd_check(vp3_reply_publish_v1($pdo,time())===1&&vp3_reply_publish_v1($pdo,time())===0,'closed Chat gets one Main Feed receipt');
    ppd_check($count('chat_conversations')===3&&$count('chat_messages')===1,'no background conversation or duplicate receipt');
    ppd_check(!str_contains(json_encode($pdo->query('SELECT * FROM chat_messages')->fetchAll()),'Private fixture'),'marker contains no request content');
    $card=fn()=>vp3_reply_card_v1($pdo,1,0,8,$id,$exchange);
    ppd_check(array_column($card()['actions'],'label')===['View photo','Request another','Analyze photo','View request'],'live actions for consented photo');
    $turn=(int)$pdo->query('SELECT assistant_message_id FROM vp3_phone_chat_turns_v1')->fetchColumn();
    $target=['message_id'=>$turn,'agent_id'=>0,'conversation_id'=>8,'exchange_id'=>$exchange,'device_id'=>$id,'version'=>3,'confirmed'=>true];
    $calls=0;
    $vision=static function($prompt,$frames,$user)use(&$calls,$image){
        ++$calls;
        ppd_check($user['id']==1&&$frames===['data:image/png;base64,'.base64_encode($image)]&&!str_contains($prompt,'Private fixture'),'only authorized photo reaches vision');
        return ['ok'=>true,'answer'=>'A test photo.'];
    };
    $operation=fn($op,$fields=[])=>vp3_reply_action_v1($pdo,1,$fields+['operation'=>$op]+$target,$vision);
    ppd_reject(403,fn()=>$operation('view',['message_id'=>$turn+1]),'exact private turn required');
    ppd_reject(403,fn()=>$operation('view',['conversation_id'=>10]),'private chat substitution blocked');
    ppd_reject(409,fn()=>$operation('again',['version'=>2]),'stale action blocked');
    ppd_reject(403,fn()=>$operation('again',['confirmed'=>false]),'repeat requires confirmation');
    ppd_reject(403,fn()=>$operation('analyze',['confirmed'=>false]),'analysis requires owner confirmation');
    ppd_check(base64_decode($operation('view')['file']['base64'])===$image&&$calls===0,'exact photo and zero analysis on view');
    $again=$operation('again')['new_id'];
    ppd_check($operation('again')['new_id']===$again&&$delivery()===2,'repeated confirmation creates a single new request');
    ppd_check($operation('analyze')['analysis']==='A test photo.'&&$operation('analyze')['analysis']==='A test photo.'&&$calls===1,'authorized analysis reused across retries');
    ppd_check(str_contains($card()['message'],'A test photo.')&&!str_contains(json_encode($pdo->query('SELECT * FROM chat_messages')->fetchAll()),'A test photo.'),'analysis rehydrates in private Chat only');
    $act('accept',['exchange_id'=>$again,'version'=>1]);
    $act('chunk',$piece($again,$png,0));
    ppd_check(vp3_reply_publish_v1($pdo,time())===1,'second submission has its own receipt');
    $nextMid=(int)$pdo->query('SELECT MAX(assistant_message_id) FROM vp3_phone_chat_turns_v1')->fetchColumn();
    ppd_reject(403,fn()=>$operation('analyze',['exchange_id'=>$again,'message_id'=>$nextMid]),'no analysis without holder consent');
    ppd_check($calls===1,'no extra provider dispatch');
    $doc=bin2hex(random_bytes(16));$accept($doc,'file_request');
    $plain=str_repeat('VP3 document ',21000);
    $act('chunk',$piece($doc,$plain,0));
    $act('chunk',['replace_digest'=>hash('sha256',$plain)]+$piece($doc,'Replacement text',0));
    ppd_check($parts()===0&&$act('verify',$desc($doc,'Replacement text'))['transfer']['state']==='complete','confirmed replacement never combines bytes');
    $text=bin2hex(random_bytes(16));$accept($text,'question');
    $answer='Résumé ✓';$textCheck=$desc($text,$answer);
    ppd_check($act('verify',$textCheck)['transfer']['state']==='ready','text draft probe');
    $act('reply',['exchange_id'=>$text,'version'=>2,'response'=>$answer]);
    ppd_check($act('verify',$textCheck)['transfer']['state']==='complete','exact UTF-8 receipt');
    ppd_reject(409,fn()=>$act('verify',$desc($text,'different')),'unrelated reply is not proof');
    ppd_check(vp3_reply_publish_v1($pdo,time())===2,'file and text responses posted');
    $canceled=bin2hex(random_bytes(16));$accept($canceled);$act('chunk',$piece($canceled,$image,0));
    vp3_phone_information_owner_v1($pdo,1,'information_cancel',$scope+['exchange_id'=>$canceled,'version'=>2]);
    ppd_check($parts()===0,'cancel clears staged bytes');
    ppd_reject(409,fn()=>$act('chunk',$piece($canceled,$image,1)),'canceled upload cannot resume');
    $expired=bin2hex(random_bytes(16));$accept($expired);$act('chunk',$piece($expired,$image,0));
    $pdo->prepare('UPDATE vp3_phone_information_v1 SET expires_epoch=? WHERE exchange_id=?')->execute([$now-1,$expired]);
    ppd_reject(409,fn()=>$act('chunk',$piece($expired,$image,1)),'expired request blocked');
    $pdo->exec('UPDATE vp3_phone_reply_parts_v1 SET expires_epoch=1');
    vp3_reply_prune_v1($pdo,time());
    ppd_check($parts()===0,'expired staging pruned');
    $closing=bin2hex(random_bytes(16));$accept($closing);$act('chunk',$piece($closing,$image,0));
    $before=vp3_phone_communication_row_v1($pdo,ppd_row($pdo,$a));
    $after=['holder_requests'=>0,'revision'=>2]+$before;
    vp3_phone_information_fence_v1($pdo,$before,$after,time());
    $pdo->exec("UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=0,revision=2");
    ppd_check($parts()===0&&$files()===0&&$count('vp3_phone_reply_reviews_v1')===0,'permission withdrawal removes drafts on server, attachments and reviews');
    ppd_check($card()['actions']===[]&&!str_contains($card()['message'],'Dave'),'old private card rechecks permission');
    ppd_reject(403,fn()=>$operation('view'),'revocation blocks downloads');
    echo 'PASS Phone reply recovery '.$GLOBALS['ppd_checks'].' checks on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
}finally{
    unset($GLOBALS['ppd_db']);$pdo=null;if($server&&$schema)$server->exec('DROP DATABASE `'.$schema.'`');if($file)@unlink($file);
    unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);
}
