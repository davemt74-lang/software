<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/agent-task-controls-v1.php';
require dirname(__DIR__).'/includes/agent-memory-scope-v410.php';
require dirname(__DIR__).'/includes/agent-brain-v122.php';
require dirname(__DIR__).'/includes/agent-memory-lifecycle-v123.php';
require dirname(__DIR__).'/includes/agent-task-lifecycle-v123.php';
require_once dirname(__DIR__).'/includes/phone-tracking-v1.php';
$dsn=(string)getenv('VP3_SECTION7_MYSQL_DSN');if(!$dsn)throw new RuntimeException('Explicit fixture DSN required.');
$pdo=new PDO($dsn,'root',(string)getenv('VP3_SECTION7_MYSQL_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$mode=$argv[1]??'';$dbName=(string)getenv('VP3_TASK_ROUTINES_DATABASE_V3');
if($mode===''){$dbName='taskroutines_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE `'.$dbName.'`');putenv('VP3_TASK_ROUTINES_DATABASE_V3='.$dbName);}
if(!preg_match('/\Ataskroutines_[a-f0-9]{12}\z/D',$dbName))throw new RuntimeException('Invalid fixture database.');$pdo->exec('USE `'.$dbName.'`');
function db(){return $GLOBALS['pdo'];}function table_exists($t){$q=db()->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$t]);return(bool)$q->fetchColumn();}
function column_exists($t,$c){$q=db()->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');$q->execute([$t,$c]);return(bool)$q->fetchColumn();}
function url($path){return $path;}function has_permission(...$a){return true;}function personal_capability_has_v242(...$a){return true;}
function knowledge_retrieval_v162_owner_session($u,$p){return (int)$u['id']===(int)($p['owner_user_id']??$u['id']);}function agent_brain_schema_ready(){return true;}function agent_brain_normalize($s){return mb_strtolower(trim($s));}
function user_data_policy_can_use_v236(...$a){return true;}function ck($ok,$why){if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;echo 'PASS '.$why.PHP_EOL;}
$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$checks=0;
$now=new DateTimeImmutable(getenv('VP3_TASK_ROUTINES_CLOCK_V3')?:'now',new DateTimeZone('UTC'));
if($mode!==''){
    $input=json_decode(getenv('VP3_TASK_ROUTINES_INPUT_V3')?:'{}',true,64,JSON_THROW_ON_ERROR);
    if($mode==='instance')$out=vp3_task_controls_execute_v1($pdo,$u,$p,1,$input,$now);
    elseif($mode==='tick')$out=['created'=>vp3_task_routine_tick_v3($pdo,$now)];
    else{
        $index=(int)($argv[2]??0);$letter=$mode==='phone-conflict'?($index%2?'b':'a'):'a';$input=$mode==='phone-conflict'?$input[$letter]:$input;
        if(in_array($mode,['phone-distinct','phone-conflict'],true))$input['request_id']='native-phone-request-'.$index;
        try{$out=vp3_task_phone_holder_v3($pdo,str_repeat($letter,43),$mode==='phone-conflict'?'task_list_check':'task_list_add',['device_id'=>str_repeat($letter,32),'generation'=>1]+$input,$now);}
        catch(RuntimeException $e){if($mode!=='phone-conflict'||$e->getCode()!==409)throw $e;$out=['conflict'=>true];}
    }
    echo json_encode($out,JSON_THROW_ON_ERROR);exit;
}
function parallelV3(string $mode,array $input):array{
    putenv('VP3_TASK_ROUTINES_INPUT_V3='.json_encode($input,JSON_THROW_ON_ERROR));$jobs=[];
    for($i=0;$i<4;$i++){$pipes=[];$proc=proc_open([PHP_BINARY,__FILE__,$mode,(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$jobs[]=[$proc,$pipes];}
    $out=[];foreach($jobs as [$proc,$pipes]){$text=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);if($code!==0||$error!=='')throw new RuntimeException('Native concurrent worker failed: '.$error.' '.$text);$out[]=json_decode($text,true,64,JSON_THROW_ON_ERROR);}return $out;
}
function controlV3(array $input):array{return vp3_task_controls_execute_v1($GLOBALS['pdo'],$GLOBALS['u'],$GLOBALS['p'],1,$input,$GLOBALS['now']);}
function makeV3(string $kind,string $name,array $extra=[]):array{return controlV3(['action'=>'save','kind'=>$kind,'title'=>$name,'request_id'=>bin2hex(random_bytes(12))]+$extra)['record'];}
try{
    $pdo->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active TINYINT,display_name VARCHAR(120)) ENGINE=InnoDB;INSERT INTO users VALUES(1,1,'Fixture owner');CREATE TABLE user_agents(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED,is_active TINYINT,display_name VARCHAR(120)) ENGINE=InnoDB;INSERT INTO user_agents VALUES(7,1,1,'Agent');CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED,user_agent_id BIGINT NULL,updated_at DATETIME NULL) ENGINE=InnoDB;INSERT INTO chat_conversations VALUES(1,1,7,NULL);CREATE TABLE chat_messages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,conversation_id BIGINT UNSIGNED,user_id INT NULL,role VARCHAR(20),message TEXT,context_json LONGTEXT) ENGINE=InnoDB;CREATE TABLE notifications(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,type VARCHAR(80),title TEXT,body TEXT,target_url TEXT,source_type VARCHAR(80),source_id BIGINT,is_read TINYINT DEFAULT 0,created_at DATETIME) ENGINE=InnoDB;CREATE TABLE agent_chat_archive(id BIGINT PRIMARY KEY,user_agent_id INT,INDEX idx_agent_archive_agent_created_v410(user_agent_id)) ENGINE=InnoDB;CREATE TABLE agent_memory_items(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,user_agent_id BIGINT NULL,memory_type VARCHAR(40),subject VARCHAR(190),memory_text LONGTEXT,memory_hash CHAR(40),memory_scope_version INT,source_archive_id BIGINT NULL,confidence FLOAT,occurrence_count INT,first_seen_at DATETIME,last_seen_at DATETIME,is_active TINYINT,metadata_json LONGTEXT,UNIQUE KEY uq_task_hash(user_id,memory_hash),INDEX idx_agent_memory_agent_type_v410(user_agent_id,memory_type),INDEX idx_agent_memory_agent_occurrence_v410(user_agent_id,occurrence_count)) ENGINE=InnoDB");
    vp3_task_lists_schema_v1($pdo);reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);vp3_task_daily_schema_v2($pdo);vp3_phone_schema_v1($pdo);vp3_task_routines_schema_v3($pdo);vp3_task_phone_shares_schema_v3($pdo);vp3_task_routines_schema_v3($pdo);vp3_task_phone_shares_schema_v3($pdo);
    ck(vp3_task_routines_ready_v3()&&vp3_task_phone_shares_ready_v3(),'native MySQL schemas are idempotent');
    foreach(['a','b'] as $letter)$pdo->prepare("INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at) VALUES(?,1,?,?,'companion','approved',1,'off',?,?,?)")->execute([str_repeat($letter,32),vp3_extension_hash_v2000(str_repeat($letter,43)),'Phone '.$letter,time(),time()+86400,time()]);
    $list=makeV3('list','Native source');$task=makeV3('task','Native item',['list_id'=>$list['id']]);$preview=controlV3(['action'=>'template_preview','source_list_id'=>$list['id'],'timezone'=>'UTC']);
    $t=controlV3(['action'=>'template_save','source_list_id'=>$list['id'],'source_revision'=>$preview['source_revision'],'name'=>'Native template','timezone'=>'UTC','request_id'=>'native-template-save'])['template'];
    $results=parallelV3('instance',['action'=>'template_instantiate','template_id'=>$t['id'],'expected_revision'=>$t['revision'],'name'=>'Concurrent instance','request_id'=>'same-native-instance']);
    ck(count(array_unique(array_column(array_column($results,'record'),'id')))===1&&(int)$pdo->query('SELECT COUNT(*) FROM agent_task_cycles_v3')->fetchColumn()===1,'four competing instance requests create one canonical list cycle');
    $first=$now->modify('+1 minute');controlV3(['action'=>'routine_save','template_id'=>$t['id'],'expected_revision'=>$t['revision'],'start_local'=>$first->format('Y-m-d\TH:i:s'),'timezone'=>'UTC','cadence'=>'daily','interval_days'=>1,'request_id'=>'native-routine-save']);
    $now=$now->modify('+2 minutes');putenv('VP3_TASK_ROUTINES_CLOCK_V3='.$now->format(DATE_ATOM));$results=parallelV3('tick',[]);
    ck(array_sum(array_column($results,'created'))===1&&(int)$pdo->query('SELECT COUNT(*) FROM agent_task_cycles_v3 WHERE routine_id IS NOT NULL')->fetchColumn()===1,'four schedulers create exactly one due routine cycle');
    $review=controlV3(['action'=>'share_read','id'=>$list['id']]);$changes=[];foreach($review['devices'] as $d)$changes[]=['device_id'=>$d['id'],'fingerprint'=>$d['fingerprint'],'expected_revision'=>$d['revision'],'enabled'=>true,'can_check'=>true,'can_add'=>true];
    controlV3(['action'=>'share_save','id'=>$list['id'],'revision'=>$review['record']['revision'],'shares'=>$changes,'request_id'=>'native-share-save']);
    $g=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_phone_shares_v3 WHERE owner_user_id=1 AND device_id=?',[str_repeat('a',32)]);$parent=vp3_task_controls_record_v1($pdo,$u,$p,'list',$list['id']);
    $add=['share_ref'=>$g['share_ref'],'share_revision'=>(int)$g['revision'],'list_revision'=>vp3_task_phone_list_revision_v3($g,$parent),'title'=>'Concurrent phone item','request_id'=>'same-native-phone-add'];
    $before=(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn();parallelV3('phone-same',$add);ck((int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn()===$before+1&&(int)$pdo->query('SELECT COUNT(*) FROM agent_task_phone_activity_v3')->fetchColumn()===1,'four identical phone retries save one item and one activity event');
    $add['title']='Different request same title';parallelV3('phone-distinct',$add);ck((int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn()===$before+2&&(int)$pdo->query('SELECT COUNT(*) FROM agent_task_phone_activity_v3')->fetchColumn()===2,'different simultaneous add keys still preserve canonical list title uniqueness');
    $inputs=[];foreach(['a','b'] as $letter){$g=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_phone_shares_v3 WHERE owner_user_id=1 AND device_id=?',[str_repeat($letter,32)]);$r=vp3_task_controls_record_v1($pdo,$u,$p,'task',$task['id']);$inputs[$letter]=['share_ref'=>$g['share_ref'],'share_revision'=>(int)$g['revision'],'task_id'=>$task['id'],'task_revision'=>$r['revision'],'done'=>true];}
    $results=parallelV3('phone-conflict',$inputs);ck(count(array_filter($results,fn($r)=>empty($r['conflict'])))===1&&count(array_filter($results,fn($r)=>!empty($r['conflict'])))===3,'competing phones cannot overwrite a changed task revision');
    ck((int)$pdo->query('SELECT COUNT(*) FROM agent_task_phone_activity_v3')->fetchColumn()===3,'concurrent check-off records one real activity event');
    makeV3('task','Fail late',['list_id'=>$list['id']]);$preview=controlV3(['action'=>'template_preview','source_list_id'=>$list['id'],'timezone'=>'UTC']);$late=controlV3(['action'=>'template_save','source_list_id'=>$list['id'],'source_revision'=>$preview['source_revision'],'name'=>'Late rollback','timezone'=>'UTC','request_id'=>'native-late-template'])['template'];
    $key=vp3_task_list_key_v1('Fail late');$pdo->exec("CREATE TRIGGER task_cycle_fail_v3 BEFORE INSERT ON agent_task_list_items_v1 FOR EACH ROW BEGIN IF NEW.item_key='$key' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected late cycle failure'; END IF; END");
    $before=[(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn(),(int)$pdo->query('SELECT COUNT(*) FROM agent_task_lists_v1')->fetchColumn(),(int)$pdo->query('SELECT COUNT(*) FROM agent_task_cycles_v3')->fetchColumn()];$failed=false;
    try{controlV3(['action'=>'template_instantiate','template_id'=>$late['id'],'expected_revision'=>$late['revision'],'name'=>'Must roll back','request_id'=>'native-late-instance']);}catch(PDOException){$failed=true;}$pdo->exec('DROP TRIGGER task_cycle_fail_v3');
    ck($failed&&$before===[(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn(),(int)$pdo->query('SELECT COUNT(*) FROM agent_task_lists_v1')->fetchColumn(),(int)$pdo->query('SELECT COUNT(*) FROM agent_task_cycles_v3')->fetchColumn()],'late native SQL failure rolls back earlier tasks and cycle receipts');
    $pdo->exec('DELETE FROM users WHERE id=1');foreach(['agent_task_templates_v3','agent_task_routines_v3','agent_task_cycles_v3','agent_task_phone_shares_v3','agent_task_phone_activity_v3'] as $table)ck((int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'owner removal cascades '.$table);
    echo "TASK_ROUTINES_MYSQL=PASS ($checks cases; four concurrent creators/schedulers/phone writers, late rollback and owner cleanup)\n";
}finally{if($pdo->inTransaction())$pdo->rollBack();$pdo->exec('DROP DATABASE `'.$dbName.'`');}
