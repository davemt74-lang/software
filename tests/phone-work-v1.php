<?php
declare(strict_types=1);
// Exercise a real pairing, private Chat, delivery pipeline and recovery ledger.
$root=sys_get_temp_dir().'/vp3-phone-work-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);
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
    $deliver=static function()use($pdo,$key,$a){
        $payloads=[];
        $sender=static function($s,$v,$payload)use(&$payloads){$payloads[]=json_decode($payload,true);return ppd_accepted();};
        $at=time();
        vp3_phone_push_delivery_run_v1($pdo,12,'vp3_phone_push_source_current_v1',$sender,$at,$key,static fn()=>$at);
        ppd_check(count($payloads)===1,'one current notification only');
        $ref=$payloads[0]['event_ref'];
        $preview=vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_push_activity_preview_v1($pdo,ppd_row($pdo,$a),['event_ref'=>$ref],$at,$a['token']));
        $tap=vp3_phone_device_v1($pdo,$a['token'],'push_resolve',['device_id'=>$a['device']['id'],'event_ref'=>$ref]);
        return [$preview['activity_preview']['body']??'',$tap['target']];
    };

    foreach(['agent-memory-scope-v410','agent-brain-v82','agent-brain-v122','agent-memory-lifecycle-v123','agent-task-lifecycle-v123','agent-task-controls-v1'] as $fileName)
        require_once dirname(__DIR__).'/includes/'.$fileName.'.php';
    if(!function_exists('setting')){function setting($key,$default=''){return $key==='personal_capabilities_seed_v242'?'1':$default;}}
    require_once dirname(__DIR__).'/includes/personal-capabilities-v242.php';
    $pdo->exec("INSERT INTO permissions VALUES('agent_brain.access')");
    $pdo->exec("INSERT INTO role_permissions VALUES('fan','agent_brain.access')");
    $pdo->exec("CREATE TABLE agent_chat_archive(id BIGINT UNSIGNED,user_agent_id BIGINT UNSIGNED)".$o);
    $pdo->exec("CREATE INDEX idx_agent_archive_agent_created_v410 ON agent_chat_archive(user_agent_id)");
    $pdo->exec("CREATE TABLE agent_memory_items(id $seq,user_id INT UNSIGNED,user_agent_id BIGINT UNSIGNED,memory_type VARCHAR(64),subject TEXT,memory_text TEXT,memory_hash VARCHAR(64) UNIQUE,memory_scope_version INTEGER,source_archive_id INTEGER,confidence REAL,occurrence_count INTEGER,first_seen_at DATETIME,last_seen_at DATETIME,is_active INTEGER,metadata_json TEXT)".$o);
    $pdo->exec("CREATE INDEX idx_agent_memory_agent_type_v410 ON agent_memory_items(user_agent_id,memory_type)");
    $pdo->exec("CREATE INDEX idx_agent_memory_agent_occurrence_v410 ON agent_memory_items(user_agent_id,occurrence_count)");
    vp3_task_lists_schema_v1($pdo);reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);vp3_task_daily_schema_v2($pdo);
    vp3_request_thread_install_v1($pdo);
    ppd_check(vp3_request_thread_ready_v1($pdo),'repeated schema upgrade');
    if(($argv[1]??'')==='--recovery'){require __DIR__.'/fixtures/phone-recovery-v1.php';return;}
    if(($argv[1]??'')==='--routines'){require __DIR__.'/fixtures/phone-routines-v1.php';return;}
    if(in_array($argv[1]??'',['--projects','--learning'],true)){require __DIR__.'/fixtures/phone-projects-v1.php';return;}
    if(($argv[1]??'')==='--delegation'){require __DIR__.'/fixtures/phone-delegation-v1.php';return;}
    $create($exchange,'question');
    $row=fn($ref)=>vp3_work_row_v1($pdo,[1,$id,$ref]);
    $do=static function($ref,$action,$extra=[],$holder=true)use($pdo,$row,$scope,$act){
        $r=$row($ref);
        $fields=$extra+['exchange_id'=>$ref,'version'=>(int)$r['version'],'work_revision'=>(int)$r['work_revision'],'work_action'=>$action];
        return $holder?$act('work',$fields):vp3_phone_information_owner_v1($pdo,1,'information_work',$scope+$fields)['information'];
    };
    $brief=fn($t)=>vp3_work_brief_v1($pdo,1,0,8,$t);
    $do($exchange,'ask',['note'=>'Which room?']);
    ppd_check($row($exchange)['state']==='pending'&&(int)$row($exchange)['version']===1,'ask before accepting, without touching the draft version');
    $marker=$pdo->query("SELECT * FROM vp3_phone_chat_turns_v1 WHERE map_link='phone_work'")->fetch();
    ppd_check($marker&&!str_contains(json_encode($marker),'Which room?')&&!str_contains(json_encode($pdo->query('SELECT * FROM chat_messages')->fetchAll()),'Which room?'),'content-free Main Feed marker');
    ppd_check(str_contains(vp3_work_card_v1($pdo,$marker,$now)['message'],'Which room?'),'live, authorized question');
    ppd_check(vp3_work_card_v1($pdo,['conversation_id'=>10]+$marker,$now)['actions']===[],'other chat cannot read private question');
    ppd_check(count($brief($now))===1&&vp3_work_brief_v1($pdo,1,0,10,$now)===[],'brief isolated to Main Feed');
    ppd_reject(403,fn()=>$do($exchange,'answer',['note'=>'Fake']),'phone cannot answer for owner');
    ppd_reject(409,fn()=>$do($exchange,'ask',['note'=>'Again']),'single open question');
    $do($exchange,'answer',['note'=>'Kitchen'],false);
    ppd_check(!$row($exchange)['work_question']&&$brief($now)===[],'answer clears the intervention without closing');
    $act('accept',['exchange_id'=>$exchange,'version'=>1]);
    $act('reply',['exchange_id'=>$exchange,'version'=>2,'response'=>'Leaking pipe behind fridge']);
    ppd_check(vp3_reply_publish_v1($pdo,time())===1,'completion published once');
    $turn=(int)$pdo->query("SELECT assistant_message_id FROM vp3_phone_chat_turns_v1 WHERE map_link='information'")->fetchColumn();
    $target=['message_id'=>$turn,'agent_id'=>0,'conversation_id'=>8,'exchange_id'=>$exchange,'device_id'=>$id,'version'=>3,'confirmed'=>true];
    $op=fn($op,$fields=[])=>vp3_reply_action_v1($pdo,1,$fields+['operation'=>$op]+$target);
    $thread=fn()=>$op('thread');
    $schedule=['due'=>$now+86400,'next'=>$now+900,'timezone'=>'America/Phoenix'];
    $send=['stamp'=>$thread()['stamp'],'title'=>'Arrange repair','message'=>'Schedule a plumber']+$schedule;
    ppd_reject(422,fn()=>$op('assign',['next'=>$send['due']]+$send),'check-in must be before deadline');
    ppd_reject(422,fn()=>$op('assign',['title'=>'']+$send),'invalid native task rolls back request');
    ppd_check($count('vp3_phone_information_v1')===1&&$count('agent_memory_items')===0,'no partial assignment');
    if(($argv[1]??'')==='--coordination'){require __DIR__.'/fixtures/phone-dispatch-v1.php';return;}
    $task=$op('assign',$send)['new_id'];$tid=(int)$row($task)['work_id'];
    $native=fn()=>vp3_task_controls_record_v1($pdo,['id'=>1],['kind'=>'system'],'task',$tid);
    ppd_check($tid>0&&$native()['title']==='Arrange repair'&&str_contains($native()['notes'],'Dave'),'assigned canonical owner task');
    ppd_check($native()['due_at']===(new DateTimeImmutable('@'.$send['due']))->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d'),'local due date stored with task');
    ppd_reject(409,fn()=>$op('assign',$send),'stale send rejected');
    ppd_check($count('agent_memory_items')===1&&$count('chat_conversations')===3,'one native task and no sidebar chats');
    [$body,$tap]=$deliver();
    ppd_check($tap['exchange_id']===$task&&str_contains($body,'Schedule a plumber'),'dynamic assignment links to the right phone request');
    ppd_reject(409,fn()=>$do($task,'started'),'cannot start before accepting');
    $act('accept',['exchange_id'=>$task,'version'=>1]);
    $do($task,'started');
    $do($task,'ask',['note'=>'Which plumber?']);
    $answer=['stamp'=>$thread()['stamp'],'target'=>$task,'work_action'=>'answer','work_revision'=>3,'note'=>'Use the regular service'];
    $op('work',$answer);
    ppd_reject(409,fn()=>$op('work',$answer),'stale owner page cannot send twice');
    [$body,$tap]=$deliver();
    ppd_check(str_contains($body,'answered your question')&&$tap['exchange_id']===$task,'answer alert opens exact request');
    $do($task,'blocked',['note'=>'Waiting for an appointment']);
    ppd_check(str_contains($brief($now)[$task]['advice'],'unblock'),'blocked intervention');
    $do($task,'in_progress',['note'=>'Appointment Thursday']);
    ppd_check($row($task)['work_stage']==='in_progress'&&(int)$row($task)['version']===2,'progress keeps acceptance, version and original deadline');
    ppd_reject(409,fn()=>$do($task,'in_progress',['work_revision'=>1]),'stale note rejected');
    ppd_reject(422,fn()=>$do($task,'snooze',['next'=>$now+90000]),'cannot snooze past deadline');
    $do($task,'snooze',['next'=>$now+1800]);
    ppd_check(vp3_work_sweep_v1($pdo,$now+900)===0,'snooze prevents premature reminder');
    ppd_check(vp3_work_sweep_v1($pdo,$now+1801)===1&&vp3_work_sweep_v1($pdo,$now+1801)===0,'one check-in across repeated sweeps');
    ppd_check((int)$row($task)['work_next']===$send['due'],'next timer now points to deadline');
    ppd_check(vp3_work_sweep_v1($pdo,$send['due'])===1&&vp3_work_sweep_v1($pdo,$send['due']+1)===0,'one overdue event');
    ppd_check(str_contains($brief($send['due'])[$task]['advice'],'Overdue'),'brief explains overdue action');
    $do($task,'reschedule',['due'=>$now+172800,'timezone'=>'UTC'],false);
    ppd_check($native()['due_at']===gmdate('Y-m-d',$now+172800),'owner reschedule updates linked task');
    $do($task,'photo');
    $photo=$pdo->query("SELECT exchange_id FROM vp3_phone_information_v1 WHERE work_evidence IS NOT NULL")->fetchColumn();
    ppd_check($photo&&$row($photo)['state']==='accepted'&&$files()===0,'optional photo slot stores no bytes');
    $do($task,'photo');
    ppd_check($count('vp3_phone_information_v1')===3,'reopening evidence composer is idempotent');
    $submit=fn($ref)=>$act('reply',['exchange_id'=>$ref,'version'=>2,'response'=>'Work finished']);
    ppd_reject(409,fn()=>$submit($task),'finish or discard optional photo first');
    $fileData=['exchange_id'=>$photo,'version'=>2,'file_base64'=>base64_encode($png),'caption'=>'After repair'];
    ppd_reject(403,fn()=>$act('attach_file',$fileData),'no implicit file sharing');
    $act('attach_file',$fileData+['share_confirmed'=>true]);
    ppd_check($op('thread_file',['target'=>$photo])['file']['sha256']===hash('sha256',$png),'reviewer sees exactly the approved attachment');
    $submit($task);$submit($task);
    ppd_check($row($task)['work_stage']==='review'&&$native()['status']==='open'&&!$row($task)['work_next'],'submission awaits owner approval and stops reminders');
    ppd_check(str_contains($brief($now)[$task]['advice'],'approve'),'brief requests completion review');
    ppd_reject(403,fn()=>$do($task,'approve'),'phone cannot approve itself');
    ppd_reject(409,fn()=>$op('resolve',['stamp'=>$thread()['stamp']]),'resolve cannot bypass approval');
    $redo=$op('changes',['stamp'=>$thread()['stamp'],'message'=>'Please confirm the final seal']+$schedule)['new_id'];
    ppd_check($row($task)['response']==='Work finished'&&$row($task)['work_stage']==='changes'&&(int)$row($redo)['work_id']===$tid,'immutable original and same task on changes');
    $act('accept',['exchange_id'=>$redo,'version'=>1]);$submit($redo);
    $approve=['stamp'=>$thread()['stamp'],'target'=>$redo,'work_action'=>'approve','work_revision'=>2];
    $op('work',$approve);
    ppd_reject(409,fn()=>$op('work',$approve),'approval cannot be replayed');
    ppd_check($native()['status']==='completed'&&$thread()['resolved']&&$brief($now)===[],'approval closes task and removes intervention');
    ppd_check(vp3_work_sweep_v1($pdo,$now+172801)===0,'no reminder after approval');
    $rating=['timing'=>'late','detail'=>'detailed','intervene'=>'blocked'];
    $op('rate',['stamp'=>$thread()['stamp']]+$rating);
    ppd_check($thread()['learning']===[],'one review does not set a preference');
    ppd_reject(422,fn()=>$op('rate',['stamp'=>$thread()['stamp'],'detail'=>'automatic']+$rating),'arbitrary feedback cannot supply instructions');
    $second=bin2hex(random_bytes(16));
    $accept($second,'question');$submit($second);
    vp3_reply_publish_v1($pdo,time());
    $turn2=(int)vp3_phone_sql_v1($pdo,"SELECT assistant_message_id FROM vp3_phone_chat_turns_v1 WHERE map_link='information' AND query_hash=?",[$second])->fetchColumn();
    $secondOp=fn($action,$fields=[])=>$op($action,['exchange_id'=>$second,'message_id'=>$turn2]+$fields);
    $otherTask=$secondOp('assign',['stamp'=>$secondOp('thread')['stamp']]+$send)['new_id'];
    ppd_check((int)$row($otherTask)['work_id']!==$tid,'same title on another request keeps distinct task identity');
    $act('accept',['exchange_id'=>$otherTask,'version'=>1]);
    $submit($otherTask);
    $secondOp('work',['stamp'=>$secondOp('thread')['stamp'],'target'=>$otherTask,'work_action'=>'approve','work_revision'=>2]);
    ppd_check($thread()['learning']===[],'submission and approval alone teach nothing');
    $secondOp('rate',['stamp'=>$secondOp('thread')['stamp']]+$rating);
    ppd_check($thread()['learning']===$rating,'two independent reviews suggest timing, detail and intervention');
    ppd_check(vp3_work_learning_v1($pdo,$row($task),10,$now)===[],'suggested settings are private to the feed');
    ppd_check(vp3_work_learning_v1($pdo,['profile_revision'=>2]+$row($task),8,$now)===[],'suggestions do not cross grant revisions');
    $op('rate',['stamp'=>$thread()['stamp'],'forget'=>true]);
    ppd_check($row($redo)['work_rating']===null,'owner can erase review');
    ppd_check($thread()['learning']===[],'forget removes suggestion immediately');
    ppd_check(!vp3_work_task_open_v1($pdo,$row($redo)),'independently closed native task cannot trigger a reminder');
    $holderData=$act('list',[]);
    ppd_check(!str_contains(json_encode($holderData),'detailed')&&!str_contains(json_encode($holderData),'Arrange repair'),'holder never sees private rating or task title');
    $profileRow=vp3_phone_communication_row_v1($pdo,ppd_row($pdo,$a));
    vp3_phone_information_fence_v1($pdo,$profileRow,['revision'=>2,'holder_requests'=>0]+$profileRow,time());
    $pdo->exec("UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=0,revision=2");
    ppd_check(!$row($task)['work_log']&&!vp3_work_event_v1($pdo,1,$id,$marker['query_hash'],$now),'withdrawal removes timeline and invalidates alerts');
    ppd_reject(403,fn()=>$thread(),'revoked conversation cannot read review');
    echo 'PASS Phone task coordination '.$GLOBALS['ppd_checks'].' checks on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
}finally{
    unset($GLOBALS['ppd_db']);$pdo=null;if($server&&$schema)$server->exec('DROP DATABASE `'.$schema.'`');if($file)@unlink($file);
    unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);
}
