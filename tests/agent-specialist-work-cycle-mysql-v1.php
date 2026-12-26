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
$pdo->exec('CREATE TABLE agent_image_generations_v1(generation_id CHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci PRIMARY KEY,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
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
// An account upgraded from a host with a different DB default has both
// collations. One image join serves both discovery and the task panel.
$collations=$pdo->query("SELECT COLLATION_NAME FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE()
    AND ((TABLE_NAME='agent_workflow_runs' AND COLUMN_NAME='source_key')
      OR (TABLE_NAME='agent_image_generations_v1' AND COLUMN_NAME='generation_id'))")->fetchAll(PDO::FETCH_COLUMN);
cycle_mysql_check(count(array_unique($collations))===2,'legacy and current key collations differ');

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
// Native wall-clock creation and explicit UTC job timestamps share a timeline.
$pdo->exec("SET time_zone='-07:00'");
$zoneRun=cycle_mysql_run(1,7,44,'planning','calendar.read',-25200-20);
$pdo->exec("UPDATE agent_workflow_runs SET started_at='".gmdate('Y-m-d H:i:s',$now-14)."' WHERE id=".$zoneRun);
$zonePage=['role'=>'planning','runs'=>0,'steps'=>0];$zoneFaults=[];$zoneHistory=vp3_specialist_recent_tasks_v1($pdo,$user,7,44,[],$now,$zoneFaults,null,true,$zonePage);
cycle_mysql_check($zoneHistory['planning'][0]['created_epoch']===$now-20
    && $zoneHistory['planning'][0]['pickup_seconds']===6,'local creation time and UTC pickup yield real queue duration');
$pdo->exec("SET time_zone='+00:00'");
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
$pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY'");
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

$usage->execute([1,7,42,null,'gmail','gmail_inbox',hash('sha256','later-reject'),'rejected',gmdate('Y-m-d H:i:s',$now)]);
$activity=vp3_specialist_task_activity_v1($pdo,1,7,[],['conversation_id'=>42,'revision'=>'fixture'])['gmail'];
cycle_mysql_check($activity['last_work_epoch']===$now-2&&$activity['last_attempt_epoch']===$now,
    'rejection changes only attempt history');

// A single role used to occupy all 25 planner slots. Distinct agents,
// Chats and accounts cannot crowd the selected role's five entries.
$pdo->beginTransaction();
$roles=array_keys(vp3_specialist_catalog_v1());
for($n=0;$n<32;$n++)cycle_mysql_run(1,7,421,'tasks','tasks.read');
foreach($roles as $role)cycle_mysql_run(1,7,421,$role,'work.prepare_private');
$foreign=[cycle_mysql_run(2,7,421,'planning','calendar.read'),cycle_mysql_run(1,8,421,'planning','calendar.read'),
    cycle_mysql_run(1,7,422,'planning','calendar.read')];
$allOpen=vp3_specialist_open_assignments_v1($pdo,1,7,['agent_id'=>7,'conversation_id'=>421,'revision'=>'fixture']);
$frequencies=array_count_values(array_column($allOpen,'role_id'));
cycle_mysql_check(count($frequencies)===28&&$frequencies['tasks']===5&&$frequencies['planning']===1
    &&!array_intersect($foreign,array_column($allOpen,'id')),
    'OB1 sees every role behind 32 Tasks jobs while unrelated accounts, agents and Chats stay out');
$pdo->rollBack();

// Model an upgrade on the same native table, with fabricated legacy success and one bad sibling.
$pdo->beginTransaction();
$legacy=json_decode($pdo->query("SELECT metadata_json FROM agent_memory_items WHERE subject='specialist-work-cycle' AND user_id=1")
    ->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
unset($legacy['split'],$legacy['binding_revision'],$legacy['quarantined']);
$legacy['specialists']['planning']['checked_epoch']=$now;
$legacy['specialists']['planning']['outcome']='no_work';
$legacy['specialists']['research']['stamp']['id']='wrong';
$pdo->exec("DELETE FROM agent_memory_items WHERE subject LIKE 'specialist-review-v2:%' AND user_id=1");
$pdo->prepare("UPDATE agent_memory_items SET metadata_json=? WHERE subject='specialist-work-cycle' AND user_id=1")
    ->execute([json_encode($legacy,JSON_THROW_ON_ERROR)]);
$old=vp3_specialist_cycle_read_v1($pdo,1,7);
cycle_mysql_check($old['specialists']['planning']['checked_epoch']===0&&$old['specialists']['planning']['next_review_epoch']===$now+300,
    'legacy success without evidence is discarded while the original deadline survives');
for($pass=1;$pass<=2;$pass++){
    vp3_initiative_in_scope_v1($user,7,static fn()=>vp3_specialist_cycle_write_v1($pdo,$user,7,$old));
    $old=vp3_specialist_cycle_read_v1($pdo,1,7);
    cycle_mysql_check($old['split']&&array_keys($old['invalid'])===['research']&&count($old['specialists'])===27,
        'migration pass '.$pass.' isolates the damaged role without losing its siblings');
}
$pdo->rollBack();

// Two independent connections compete for the same owner, then a crashed reservation expires.
$peer=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',$password,$options);
$peer->exec('SET SESSION innodb_lock_wait_timeout=1');
$peer->exec("SET time_zone='+00:00'");
$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$user);
$peer->beginTransaction();
$contended=false;
try{vp3_initiative_owner_lock_v1($peer,$user);}
catch(PDOException $error){$contended=($error->errorInfo[1]??null)===1205;}
$peer->rollBack();
cycle_mysql_check($contended,'second worker cannot reserve the same owner until the first commits');
$role='planning';
$at=$now+300;
$first=vp3_review_claim_v2($saved['specialists'][$role],$at);
cycle_mysql_check(is_string($first),'first claim reserved');
$persist=static function(PDO $conn,array $state)use($user):void{
    $old=$GLOBALS['pdo'];
    $GLOBALS['pdo']=$conn;
    try{
        vp3_initiative_in_scope_v1($user,7,static fn()=>vp3_specialist_cycle_write_v1($conn,$user,7,$state));
        $conn->commit();
    }finally{$GLOBALS['pdo']=$old;}
};
$persist($pdo,$saved);
$peer->beginTransaction();
vp3_initiative_owner_lock_v1($peer,$user);
$loaded=vp3_specialist_cycle_read_v1($peer,1,7);
cycle_mysql_check(vp3_review_claim_v2($loaded['specialists'][$role],$at+1)===null,'the peer sees the active lease');
$at+=VP3_REVIEW_LEASE_V2;
$second=vp3_review_claim_v2($loaded['specialists'][$role],$at);
cycle_mysql_check($second!==null&&$second!==$first,'expiry permits one replacement');
$persist($peer,$loaded);
$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$user);
$loaded=vp3_specialist_cycle_read_v1($pdo,1,7);
$proof=vp3_review_result_v2($role,['coverage'=>[$role=>'ready'],'items'=>[]]);
cycle_mysql_check(!vp3_review_finish_v2($loaded['specialists'][$role],$first,$proof,$at+1)
    &&!$loaded['specialists'][$role]['checked_epoch'],'late first worker cannot write an inspection');
cycle_mysql_check(vp3_review_finish_v2($loaded['specialists'][$role],$second,$proof,$at+2)
    &&!vp3_review_finish_v2($loaded['specialists'][$role],$second,$proof,$at+3),'only one completion is accepted');
$loaded['next_review_epoch']=vp3_review_next_v2($loaded['specialists'],$at+2);
$persist($pdo,$loaded);
$peer->exec("UPDATE agent_memory_items SET metadata_json='bad' WHERE subject='specialist-review-v2:research' AND user_id=1");
$loaded=vp3_specialist_cycle_read_v1($peer,1,7);
cycle_mysql_check(array_keys($loaded['invalid'])===['research']&&$loaded['specialists'][$role]['checked_epoch']===$at+2,
    'one damaged child does not conceal the saved inspection');
$peer->exec("UPDATE agent_memory_items SET metadata_json='{}' WHERE subject='specialist-work-cycle' AND user_id=1");
$loaded=vp3_specialist_cycle_read_v1($pdo,1,7);
cycle_mysql_check($loaded['specialists'][$role]['checked_epoch']===$at+2,'a damaged index can be rebuilt from the individual rows');

// A full first window of future actions must not hide a runnable job or reorder its steps.
$pdo->exec("UPDATE agent_workflow_runs SET status='cancelled' WHERE owner_user_id=2");
$actor=['id'=>2,'is_active'=>1];
for($i=1;$i<=26;$i++){
    $pageRun=cycle_mysql_run(2,7,42,'planning','calendar.read');
    if($i<=25)$pdo->exec("UPDATE agent_workflow_actions SET available_at='2099-01-01 00:00:00' WHERE run_id=".$pageRun);
}
$found=agent_job_claim_next_v1900($pdo,$actor,'cloud','cloud-fixture',25,$selection);
cycle_mysql_check(($found['run_id']??null)===$pageRun&&$selection==='claimed','26th candidate is serviceable behind 25 future actions');
cycle_mysql_check(!agent_job_claim_next_v1900($pdo,$actor,'cloud','different-worker',25,$selection)
    &&$selection==='no_eligible_work','ineligible candidates differ from an empty queue and cannot replay');
cycle_mysql_check((int)$pdo->query("SELECT COUNT(*) FROM agent_workflow_actions WHERE available_at>'2098-01-01' AND status='executing'")->fetchColumn()===0,
    'future actions were untouched');
for($i=26;$i<=51;$i++){
    $farRun=cycle_mysql_run(2,7,42,'planning','calendar.read');
    if($i<51)$pdo->exec("UPDATE agent_workflow_actions SET available_at='2099-01-01 00:00:00' WHERE run_id=".$farRun);
}
cycle_mysql_check(!agent_job_claim_next_v1900($pdo,$actor,'cloud','first-pass',25,$selection)
    &&$selection==='search_deferred','a bounded scan ending before the 51st action reports deferred search');
$far=agent_job_claim_next_v1900($peer,$actor,'cloud','second-pass',25,$selection);
cycle_mysql_check(($far['run_id']??null)===$farRun&&$selection==='claimed','the next pass resumes beyond two blocked pages');
vp3_role_install_v3($pdo);vp3_role_install_v3($peer);
$scope=[1,7,42,str_repeat('b',32)];
$keys=[];
foreach(array_merge(array_keys(vp3_specialist_catalog_v1()),['ob1']) as $id){
    $hash=hash('sha256',$id);
    $keys[]=vp3_role_record_v3($pdo,$scope,$id,'report',$hash,$hash,$hash,'verified',1,$now,$now,$now+600);
    vp3_role_record_v3($peer,$scope,$id,'report',$hash,$hash,$hash,'verified',1,$now,$now+1,$now+600);
}
cycle_mysql_check(count(vp3_role_rows_v3($peer,$scope,'report',$now))===29,'two connections replay 29 unique records after an idempotent migration');
$pdo->beginTransaction();vp3_role_accept_v3($pdo,$scope,$keys,'ob1',$now,72);$pdo->rollBack();
vp3_role_accept_v3($peer,$scope,$keys,'mind',$now+1);
$records=vp3_role_rows_v3($pdo,$scope,'report',$now);
cycle_mysql_check(!array_sum(array_column($records,'ob1_epoch'))&&array_sum(array_column($records,'mind_epoch'))===29*($now+1),
    'a failed OB1 transaction leaves all 29 Top of Mind positions independent');
vp3_role_accept_v3($pdo,$scope,array_slice($keys,0,2),'ob1',$now+2,73);
vp3_role_accept_v3($peer,$scope,array_slice($keys,0,2),'ob1',$now+3,74);
cycle_mysql_check(array_sum(array_column(vp3_role_rows_v3($pdo,$scope,'report',$now),'run_id'))===146,
    'an exact retry preserves the first two OB1 run receipts');
require __DIR__.'/fixtures/inspection-inbox-v7.php';
inspection_inbox_cases_v7($pdo,$peer,'cycle_mysql_check');
require __DIR__."/fixtures/specialist-concurrency-v1.php";
stress_workers_v1($pdo,$database,$runInsert,$actionInsert);
// The hosting database can use a local zone even though JSON review
// deadlines are absolute. A future review must also stay future.
require_once dirname(__DIR__).'/includes/agent-initiative-v1.php';
require_once dirname(__DIR__).'/includes/agent-cognitive-loop-v310.php';
if(!function_exists('agent_runtime_v125_trace')){function agent_runtime_v125_trace(string $event,array $data=[]):void{}}
$pdo->exec("SET time_zone='-07:00'");
$pdo->exec("INSERT INTO agent_memory_items(user_id,user_agent_id,memory_type,subject,memory_text,memory_hash,
    memory_scope_version,confidence,occurrence_count,first_seen_at,last_seen_at,is_active,metadata_json)
    VALUES(1,7,'initiative_policy','owner-opt-in','',SHA1('owner-test'),1,1,1,NOW(),NOW(),1,'{\"enabled\":true}')");
$deadline=$pdo->prepare("UPDATE agent_memory_items SET metadata_json=? WHERE user_id=1 AND user_agent_id=7
    AND memory_type='initiative_sweep' AND subject='specialist-work-cycle'");
$deadline->execute([json_encode(['next_review_epoch'=>time()-10])]);
$due=vp3_initiative_sweep_v1($pdo,1,true);
$pdo->exec("SET time_zone='+05:30'");
$deadline->execute([json_encode(['next_review_epoch'=>time()+180])]);
$future=vp3_initiative_sweep_v1($pdo,1,true);
cycle_mysql_check($due['visited']===1&&$future['visited']===0,'a non-UTC SQL session neither starves nor advances an absolute review deadline');
$pdo->exec("SET time_zone='+00:00'");
if(!function_exists('has_permission')){function has_permission(...$args):bool{return true;}}
if(!function_exists('personal_capability_has_v242')){function personal_capability_has_v242(...$args):bool{return true;}}
if(!function_exists('personal_knowledge_available')){function personal_knowledge_available(...$args):bool{return true;}}
require_once dirname(__DIR__).'/includes/agent-curiosity-screen-v1.php';
$pdo->exec("CREATE TABLE agent_screen_sessions_v1(owner_user_id INT,agent_id INT,session_id VARCHAR(48) COLLATE utf8mb4_general_ci,status VARCHAR(10));
    CREATE TABLE agent_screen_reviews_v1(owner_user_id INT,capture_id VARCHAR(48) COLLATE utf8mb4_general_ci,state VARCHAR(16));
    CREATE TABLE agent_screen_captures_v1(owner_user_id INT,session_id VARCHAR(48),capture_id VARCHAR(48),memory_id INT,
        revision VARCHAR(64),captured_at VARCHAR(32),body_json TEXT,kind VARCHAR(16))");
cycle_mysql_check(vp3_curiosity_screen_briefs_v1($pdo,$user,7)===[],'old and new screen tables with different collations can be inspected together');

// Studio pins its own collation. A saved Agent Eyes reference can inherit a
// different hosting default. Consent revisions are exact tokens, not names.
require_once dirname(__DIR__).'/includes/agent-specialist-connected-v5.php';
require_once dirname(__DIR__).'/includes/agent-eyes-photoshoot.php';
require_once dirname(__DIR__).'/includes/agent-try-on-v1.php';
$pdo->exec("CREATE TABLE studio_participants(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED,
    is_active TINYINT,local_visual_consent TINYINT,local_visual_consent_revision CHAR(32) NOT NULL,display_name VARCHAR(30))
    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
vp3_shoot_install($pdo);
$pdo->exec("ALTER TABLE vp3_eyes_account_looks MODIFY visual_revision CHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL");
$visual=str_repeat('ab',16);
$pdo->prepare('INSERT INTO studio_participants VALUES(501,1,1,1,?,NULL)')->execute([$visual]);
$pdo->prepare("INSERT INTO vp3_eyes_account_looks(owner_id,agent_id,chat_id,participant_id,visual_revision,revision,photo)
    VALUES(1,7,170,501,?,?,'PRIVATE IMAGE BYTES')")->execute([$visual,str_repeat('c',32)]);
$pdo->exec("CREATE TABLE vp3_participant_creative_photos_v1(
    owner_user_id INT,agent_id INT,conversation_id INT,participant_id BIGINT UNSIGNED,
    photo BLOB,visual_revision CHAR(32),revision CHAR(32)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
$pdo->exec('INSERT INTO vp3_participant_creative_photos_v1 SELECT owner_id,agent_id,chat_id,participant_id,
    photo,visual_revision,revision FROM vp3_eyes_account_looks');
$portraits=static fn():array=>[
    (bool)vp3_shoot_looks($pdo,[1,7,170]),
    (bool)vp3_shoot_account_reference($pdo,[1,7,170],'profile:501:'.$visual),
    (bool)vp3_try_on_portraits($pdo,1,7,170),
];
cycle_mysql_check($portraits()===[true,true,true],'Photo lists, single references and Try On use exact matching consent');
$eyesPage=static fn(int $chat=170,int $agent=7,int $owner=1):array=>vp3_connected_eyes_page_v5($pdo,
    ['user'=>['id'=>$owner],'agent_id'=>$agent,'conversation_id'=>$chat],0);
[$coverage,$reports]=$eyesPage();
cycle_mysql_check($coverage==='ready'&&array_column($reports,'observed')===['authorized_reference_only']
    &&!str_contains(json_encode($reports,JSON_THROW_ON_ERROR),'PRIVATE IMAGE BYTES'),
    'Agent Eyes reads only authorized reference metadata across different Studio and account collations');
cycle_mysql_check(!$eyesPage(171)[1]&&!$eyesPage(170,8)[1]&&!$eyesPage(170,7,2)[1],
    'Agent Eyes references cannot cross Chat, agent or owner boundaries');
$consent=$pdo->prepare('UPDATE studio_participants SET local_visual_consent_revision=?,local_visual_consent=? WHERE id=501');
$consent->execute([str_repeat('d',32),1]);
cycle_mysql_check(!$eyesPage()[1],'Agent Eyes excludes a stale consent revision');
$consent->execute([strtoupper($visual),1]);
cycle_mysql_check(!$eyesPage()[1],'Agent Eyes excludes a case-only consent mismatch under case-insensitive collations');
cycle_mysql_check($portraits()===[false,false,false],'Neither Photoshoot nor Try On accepts case variants');
$consent->execute([$visual,0]);
cycle_mysql_check($portraits()===[false,false,false],'Revocation immediately hides both types of portrait');
cycle_mysql_check(!$eyesPage()[1],'Agent Eyes excludes a revoked reference even when revisions match');
// Use native time boundaries, correlated receipts and mixed-collation image joins.
require_once dirname(__DIR__).'/includes/ddd-productivity-v1.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-sources-v1.php';
$pdo->exec("ALTER TABLE agent_image_generations_v1 ADD COLUMN asset_id BIGINT NULL");
$prodScope=[1,7,42,'fixture'];$prodIssues=[];
$nativeRuns=vp3_prod_run_rows_v1($pdo,$prodScope,$now-3600,[],$prodIssues);
cycle_mysql_check(!$prodIssues&&in_array($image,array_map('intval',array_column($nativeRuns,'id')),true)
    &&in_array($coding,array_map('intval',array_column($nativeRuns,'id')),true),'DDD joins real workflow rows, receipt attempts and scoped image records');
$slot=intdiv($now,VP3_PROD_SLOT_V1);
$epochs=['ob1'=>str_repeat('c',64)];
vp3_initiative_in_scope_v1($user,7,static function()use($user,$slot,$epochs,$prodScope,$now):void{
    $payload=['at'=>$now,'began'=>$now,'events'=>[],'epochs'=>$epochs,'minutes'=>[$now=>['ob1'=>[$now,1,0]]],'issues'=>[]];
    agent_brain_v122_upsert_system_memory($user,'initiative_sweep',vp3_prod_key_v1($slot),'Native test.',
        ['slot'=>$slot,'scope'=>$prodScope,'conversation_id'=>42,'history'=>vp3_prod_pack_v1($payload)]);
});
$historyBlocks=iterator_to_array(vp3_prod_blocks_v1($pdo,$prodScope,$epochs,$slot-1,$slot,$prodIssues));
cycle_mysql_check(!$prodIssues&&($historyBlocks[$slot]['minutes'][$now]['ob1']??null)===[$now,1,0]
    &&!iterator_to_array(vp3_prod_blocks_v1($pdo,[1,7,43,'fixture'],$epochs,$slot-1,$slot,$prodIssues)),
    'Compressed history round-trips through the native database and checks the complete policy scope');
echo "SPECIALIST_WORK_CYCLE_MYSQL_V1=PASS ($checks cases)\n";
