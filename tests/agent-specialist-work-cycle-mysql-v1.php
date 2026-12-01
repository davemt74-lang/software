<?php
declare(strict_types=1);

// Disposable native MySQL/MariaDB. The production schemas, JSON selectors, memory writer and read models run unchanged.
$serverDsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if($serverDsn===''){echo "SPECIALIST_WORK_CYCLE_MYSQL_V1=SKIP (VP3_TEST_MYSQL_DSN is not set)\n";exit;}
if(!str_starts_with($serverDsn,'mysql:'))throw new RuntimeException('A native MySQL DSN is required.');
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$password=getenv('VP3_TEST_MYSQL_PASSWORD')?:getenv('VP3_TEST_MYSQL_PASS')?:'';
$server=new PDO($serverDsn,getenv('VP3_TEST_MYSQL_USER')?:'root',$password, $options);
$database='vp3_specialist_cycle_'.bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS `'.$database.'`'));
$dsn=rtrim((string)preg_replace('/;dbname=[^;]+/','',$serverDsn),';').';dbname='.$database;
$pdo=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',$password, $options);
$pdo->exec("SET time_zone='+00:00'");
function db():PDO{return $GLOBALS['pdo'];}
function table_exists(string $name):bool{$q=db()->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$name]);return $q->fetchColumn()!==false;}
function column_exists(string $table,string $name):bool{$q=db()->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');$q->execute([$table,$name]);return $q->fetchColumn()!==false;}
function agent_brain_schema_ready():bool{return table_exists('agent_memory_items');}
function agent_brain_normalize(string $value):string{return strtolower(trim($value));}
function url(string $path):string{return $path;}
require_once dirname(__DIR__).'/includes/agent-memory-scope-v410.php';
require_once dirname(__DIR__).'/includes/agent-brain-v122.php';
require_once dirname(__DIR__).'/includes/agent-top-of-mind-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active TINYINT NOT NULL); INSERT INTO users VALUES(1,1),(2,1)');
agent_job_engine_ensure_schema_v1900($pdo);
$pdo->exec('CREATE TABLE agent_memory_items(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED NOT NULL,user_agent_id BIGINT NULL,
    memory_type VARCHAR(40) NOT NULL,subject VARCHAR(190) NOT NULL,memory_text TEXT NOT NULL,memory_hash CHAR(40) NOT NULL,memory_scope_version INT NOT NULL,
    source_archive_id BIGINT NULL,confidence DOUBLE NOT NULL,occurrence_count INT NOT NULL,first_seen_at DATETIME NOT NULL,last_seen_at DATETIME NOT NULL,
    is_active TINYINT NOT NULL,metadata_json MEDIUMTEXT NOT NULL,UNIQUE(user_id,memory_hash))');
$pdo->exec('CREATE TABLE agent_image_generations_v1(generation_id CHAR(36) PRIMARY KEY,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
    conversation_id BIGINT NOT NULL,run_id BIGINT NOT NULL UNIQUE,config_json TEXT NOT NULL)');
$pdo->exec('CREATE TABLE ai_execution_ledger(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED NOT NULL,
    agent_id BIGINT NULL,conversation_id BIGINT NULL,run_id BIGINT NULL,specialist_key VARCHAR(40) NOT NULL,
    service_key VARCHAR(40) NOT NULL,service_job_key CHAR(64) NULL,service_status VARCHAR(16) NOT NULL,created_at DATETIME NOT NULL)');
$checks=0;
function cycle_mysql_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);++$GLOBALS['checks'];echo 'PASS '.$label.PHP_EOL;}
$now=time();$user=['id'=>1,'is_active'=>1];
$access=vp3_specialist_cycle_access_v1($pdo,$user);
$initial=vp3_specialist_cycle_reduce_v1([],$access,[],$now);
vp3_initiative_in_scope_v1($user,7,static function()use($pdo,$user,$initial):void{
    $pdo->beginTransaction();vp3_specialist_cycle_write_v1($pdo,$user,7,$initial);$pdo->commit();
});
$saved=vp3_specialist_cycle_read_v1($pdo,1,7);
cycle_mysql_check($saved['specialists']['research']['idle_since_epoch']===$now&&$saved['next_review_epoch']===$now+300,
    'native memory writer and reader preserve per-specialist timestamps without a new table');
cycle_mysql_check(vp3_specialist_cycle_read_v1($pdo,1,0)===[]&&vp3_specialist_cycle_read_v1($pdo,2,7)===[],
    'SQL NULL System scope cannot borrow another Agent’s cycle');
$runInsert=$pdo->prepare("INSERT INTO agent_workflow_runs(owner_user_id,agent_id,source_kind,source_key,dedupe_key,title,goal,status,execution_target,capability_key,created_at,updated_at)
    VALUES(?,?,?,?,?,'PRIVATE SOURCE TITLE',?,'approved','cloud',?,?,?)");
$actionInsert=$pdo->prepare("INSERT INTO agent_workflow_actions(run_id,owner_user_id,sequence_no,action_key,action_type,label,status,execution_target,capability_key)
    VALUES(?,?,1,'native-fixture','execute','Private task','queued','cloud',?)");
function cycle_mysql_run(int $owner,int $agent,int $cid,string $specialist,string $tool,int $offset=0,string $kind='agent_initiative'):int{
    $goal=['binding'=>['agent_id'=>$agent,'conversation_id'=>$cid,'revision'=>'fixture'],
        '_specialist_management'=>['id'=>$specialist],'tool'=>$tool,'conversation_id'=>$cid,
        'sources'=>[],'primary'=>'task:123','focus'=>'PRIVATE MODEL PROMPT'];
    $key=$kind==='image_generation'?'12345678-1234-4234-8234-123456789abc':bin2hex(random_bytes(24));
    $cap=$kind==='coding_canvas'?'coding.build':($kind==='image_generation'?'images.generate':'initiative.prepare');
    $at=gmdate('Y-m-d H:i:s',$GLOBALS['now']+$offset);
    $GLOBALS['runInsert']->execute([$owner,$agent?:null,$kind,$key,hash('sha256',$key),json_encode($goal,JSON_THROW_ON_ERROR),$cap,$at,$at]);
    $id=(int)db()->lastInsertId();$GLOBALS['actionInsert']->execute([$id,$owner,$cap]);return $id;
}
$ids=[];
foreach(['tasks'=>'tasks.read','planning'=>'calendar.read','research'=>'topic.research'] as $id=>$tool){
    for($i=0;$i<7;$i++)$ids[$id][]=cycle_mysql_run(1,7,42,$id,$tool,-70+$i);
}
cycle_mysql_run(2,7,42,'planning','calendar.read');cycle_mysql_run(1,8,42,'planning','calendar.read');cycle_mysql_run(1,7,43,'planning','calendar.read');
$coding=cycle_mysql_run(1,7,42,'coding','',-10,'coding_canvas');
$image=cycle_mysql_run(1,7,42,'image-generator','',-9,'image_generation');
$pdo->prepare("UPDATE agent_workflow_runs SET origin='chat' WHERE id=?")->execute([$image]);
$imageSource=$pdo->query('SELECT source_key FROM agent_workflow_runs WHERE id='.$image)->fetchColumn();
$pdo->prepare('INSERT INTO agent_image_generations_v1 VALUES(?,1,7,42,?,?)')->execute([$imageSource,$image,'{}']);
$history=vp3_specialist_recent_tasks_v1($pdo,$user,7,42,[],$now);
foreach(['tasks','planning','research'] as $id){
    cycle_mysql_check(array_column($history[$id],'run_id')===array_reverse(array_slice($ids[$id],-5)),
        $id.' returns exactly its latest five native assignments with MySQL JSON semantics');
}
cycle_mysql_check($history['coding'][0]['run_id']===$coding&&$history['image-generator'][0]['run_id']===$image,
    'the real Coding and Image queues join the same task history without copying prompts or assets');
cycle_mysql_check(!str_contains(json_encode($history),'PRIVATE')&&$history['planning'][0]['last_engagement_epoch']===null,
    'generic metadata hides unverified source text and does not invent engagement');
$engaged=$ids['planning'][5];
agent_workflow_event_v1400($pdo,1,$engaged,'initiative_owner_decision','completed','completed','owner','Owner answered the task.');
agent_workflow_event_v1400($pdo,1,$ids['planning'][6],'approved','queued','approved','scheduler','Scheduled approval.');
agent_workflow_event_v1400($pdo,2,$ids['planning'][4],'initiative_owner_decision','completed','completed','owner','Wrong account event.');
$history=vp3_specialist_recent_tasks_v1($pdo,$user,7,42,[],$now+1);$planning=array_column($history['planning'],null,'run_id');
cycle_mysql_check($planning[$engaged]['last_engagement_epoch']!==null&&$planning[$ids['planning'][6]]['last_engagement_epoch']===null
    &&$planning[$ids['planning'][4]]['last_engagement_epoch']===null,
    'native owner events attach only to the same owner’s exact task, never scheduler activity');
$action=(int)$pdo->query('SELECT id FROM agent_workflow_actions WHERE run_id='.$coding)->fetchColumn();
$pdo->prepare("UPDATE agent_workflow_runs SET status='executing',current_action_id=?,lease_expires_at=?,progress_message='Building the approved Canvas' WHERE id=?")
    ->execute([$action,gmdate('Y-m-d H:i:s',$now+60),$coding]);
$pdo->prepare("UPDATE agent_workflow_actions SET status='executing',attempt_count=1,started_at=UTC_TIMESTAMP(),heartbeat_at=UTC_TIMESTAMP() WHERE id=?")->execute([$action]);
$task=vp3_specialist_recent_tasks_v1($pdo,$user,7,42,[],$now)['coding'][0];
cycle_mysql_check($task['state']==='working'&&$task['phase']==='coding','actual native Coding lease supports the Coding phase');
$pdo->prepare('UPDATE agent_workflow_runs SET lease_expires_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',$now-1),$coding]);
cycle_mysql_check(vp3_specialist_recent_tasks_v1($pdo,$user,7,42,[],$now)['coding'][0]['state']==='interrupted',
    'expired leases do not stay Working on the native database');
$activity=vp3_specialist_task_activity_v1($pdo,1,7);
cycle_mysql_check($activity['coding']['last_work_epoch']>0&&$activity['coding']['pending']&&$activity['planning']['pending'],
    'native aggregate reads actual work and pending queues for the correct Agent');
$codingAccess=vp3_specialist_runtime_access_v1($pdo,$user,'coding',true);$codingAccess['ready']=true;
$codingAccess['entitlement_revision']=hash('sha256','native-current-policy');
$goal=json_decode((string)$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$coding)->fetchColumn(),true);
$goal['_specialist_management']=vp3_specialist_runtime_stamp_v1($codingAccess);
$pdo->prepare('UPDATE agent_workflow_runs SET goal=? WHERE id=?')->execute([json_encode($goal,JSON_THROW_ON_ERROR),$coding]);
cycle_mysql_check(vp3_specialist_task_activity_v1($pdo,1,7,['coding'=>$codingAccess])['coding']['pending'],
    'native generation fences recognize an assignment under the exact current specialist policy');
$codingAccess['generation']++;
cycle_mysql_check(!vp3_specialist_task_activity_v1($pdo,1,7,['coding'=>$codingAccess])['coding']['pending'],
    'an old native policy generation cannot block fresh specialist work');
$usage=$pdo->prepare('INSERT INTO ai_execution_ledger(user_id,agent_id,conversation_id,run_id,specialist_key,service_key,service_job_key,service_status,created_at)
    VALUES(?,?,?,?,?,?,?,?,?)');
$job=hash('sha256','one-direct-analysis');
$usage->execute([1,7,42,null,'gmail','gmail_inbox',$job,'failed',gmdate('Y-m-d H:i:s',$now-5)]);
$usage->execute([1,7,42,null,'gmail','gmail_inbox',$job,'completed',gmdate('Y-m-d H:i:s',$now-2)]);
$usage->execute([1,7,42,null,'gmail','gmail_inbox',hash('sha256','admission-only'),'pending',gmdate('Y-m-d H:i:s',$now-1)]);
$usage->execute([1,7,42,$coding,'coding','coding_build',hash('sha256','already-in-workflow'),'completed',gmdate('Y-m-d H:i:s',$now-1)]);
$usage->execute([2,7,42,null,'gmail','gmail_inbox',hash('sha256','foreign-account'),'completed',gmdate('Y-m-d H:i:s',$now-1)]);
$usage->execute([1,8,42,null,'gmail','gmail_inbox',hash('sha256','foreign-agent'),'completed',gmdate('Y-m-d H:i:s',$now-1)]);
$usage->execute([1,7,43,null,'gmail','gmail_inbox',hash('sha256','foreign-chat'),'completed',gmdate('Y-m-d H:i:s',$now-1)]);
$direct=vp3_specialist_recent_tasks_v1($pdo,$user,7,42,[],$now);
cycle_mysql_check(count($direct['gmail'])===2&&$direct['gmail'][0]['state']==='unverified'
    &&$direct['gmail'][1]['state']==='step_completed'&&$direct['gmail'][1]['last_engagement_epoch']===null,
    'direct analysis retries form one honest step; pending admission is neither completion nor active work');
cycle_mysql_check(count($direct['coding'])===1&&!str_contains(json_encode($direct),'foreign'),
    'usage receipts do not duplicate a native task or borrow another owner, Agent or Chat');
cycle_mysql_check(vp3_specialist_task_activity_v1($pdo,1,7)['gmail']['last_work_epoch']>0,
    'actual direct specialist analysis also advances its native resting clock');
$before=$pdo->query("SELECT COUNT(*) FROM agent_workflow_events")->fetchColumn();
$pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
vp3_specialist_recent_tasks_v1($pdo,$user,7,42,[],$now);vp3_specialist_cycle_read_v1($pdo,1,7);$pdo->commit();
cycle_mysql_check($pdo->query('SELECT COUNT(*) FROM agent_workflow_events')->fetchColumn()===$before,
    'history and cycle reads run successfully inside a native read-only transaction');
echo "SPECIALIST_WORK_CYCLE_MYSQL_V1=PASS ($checks cases)\n";
