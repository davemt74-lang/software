<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
const VP3_SCHEDULE_SECONDS_V1=60;
require_once __DIR__.'/../includes/agent-ob1-executive-v1.php';
require_once __DIR__.'/../includes/agent-initiative-response-v1.php';
function db():PDO{return $GLOBALS['db'];}
function table_exists($name):bool{return schema_metadata_table_exists(db(),$name);}
function column_exists($name,$column):bool{return schema_metadata_column_exists(db(),$name,$column);}
function agent_brain_schema_ready():bool{return true;}
function agent_brain_normalize($value):string{return trim($value);}
function has_permission($permission,$user,$reload=false):bool{return (int)$user['id']===1;}
function check(bool $ok,string $why):void{
    if(!$ok)throw new RuntimeException($why);
    $GLOBALS['checks']++;
}
// Single connection. SQLite supports the transaction but lacks MySQL row-lock syntax.
final class SchedulerFixture extends PDO{
    public bool $legacy=false;
    public function getAttribute(int $attribute):mixed{
        if($this->legacy&&$attribute===PDO::ATTR_SERVER_VERSION)return '3.24.0';
        return parent::getAttribute($attribute);
    }
    public function prepare(string $query,array $options=[]):PDOStatement|false{
        return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);
    }
}
$checks=0;$now=time();
$db=new SchedulerFixture('sqlite::memory:');
$db->sqliteCreateFunction('UTC_TIMESTAMP',static fn()=>gmdate('Y-m-d H:i:s'));
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INT);
    INSERT INTO users VALUES(1,1);
    CREATE TABLE agent_memory_items(id INTEGER PRIMARY KEY,user_id INT,user_agent_id INT,memory_type TEXT,
        subject TEXT,memory_hash TEXT,is_active INT,metadata_json TEXT,last_seen_at TEXT);
    CREATE TABLE agent_workflow_runs(id INTEGER PRIMARY KEY,owner_user_id INT,agent_id INT,source_kind TEXT,
        source_key TEXT,execution_target TEXT,status TEXT,updated_at TEXT,created_at TEXT,goal TEXT,capability_key TEXT,
        lease_owner TEXT,lease_expires_at TEXT,current_action_id INT,next_attempt_at TEXT,workflow_type TEXT,lease_token TEXT,
        approval_status TEXT DEFAULT 'approved',requires_approval INT,dedupe_key TEXT,heartbeat_at TEXT,progress_percent INT,
        progress_message TEXT,max_attempts INT,retry_backoff_seconds INT,timeout_seconds INT,attempt_count INT,started_at TEXT,
        work_priority INT DEFAULT 0,last_error_class TEXT,pause_requested_at TEXT,paused_at TEXT,paused_from_status TEXT);
    CREATE TABLE agent_workflow_actions(id INTEGER PRIMARY KEY,run_id INT,owner_user_id INT,sequence_no INT,
        execution_target TEXT,status TEXT,available_at TEXT,capability_key TEXT,action_key TEXT,requires_approval INT,
        heartbeat_at TEXT,progress_percent INT,progress_message TEXT,max_attempts INT,timeout_seconds INT,attempt_count INT,started_at TEXT);
    CREATE TABLE agent_workflow_action_dependencies(owner_user_id INT,action_id INT,depends_on_action_id INT);
    CREATE TABLE agent_workflow_receipts(id INT);
    CREATE TABLE agent_workflow_events(run_id INT,owner_user_id INT,event_type TEXT,from_status TEXT,to_status TEXT,
        actor_kind TEXT,summary TEXT,metadata_json TEXT);");
$user=['id'=>1,'is_active'=>1];
$policy=['owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>41,'revision'=>str_repeat('a',32),'enabled'=>true];
$db->prepare("INSERT INTO agent_memory_items VALUES (1,1,7,'initiative_policy','owner-opt-in',?,1,?,NULL)")
    ->execute([vp3_agent_memory_scope_hash_v410(7,agent_brain_v122_memory_hash('initiative_policy','owner-opt-in')),json_encode($policy)]);
$previous=gmdate('Y-m-d H:i:s',$now-60);
foreach([[1,7,41],[2,7,41],[1,8,41],[1,7,42]] as [$uid,$agent,$chat]){
    $db->prepare("INSERT INTO agent_memory_items VALUES(NULL,?,?,'initiative_sweep','last-review',NULL,1,?,?)")
        ->execute([$uid,$agent,json_encode(['conversation_id'=>$chat]+$policy),$previous]);
}
$push=static function(int $id,int $age,int $due,int $attempts=0,?string $lane=null)use($db,$policy,$now):void{
    $cap=$lane===null?'initiative.plan':'initiative.prepare';
    $created=gmdate('Y-m-d H:i:s',$now-$age);
    $payload=['binding'=>$policy,'sources'=>['task:1'=>'r1']];
    if($lane!==null)$payload['opportunity_lane']=$lane;
    $db->prepare("INSERT INTO agent_workflow_runs(id,owner_user_id,agent_id,source_kind,source_key,execution_target,
        status,updated_at,created_at,goal,capability_key,next_attempt_at,workflow_type,attempt_count)
        VALUES (?,1,7,'agent_initiative',?,'cloud','approved',?,?,?,?,?,'initiative',?)")
        ->execute([$id,'job:'.$id,$created,$created,json_encode($payload),$cap,gmdate('Y-m-d H:i:s',$now-$due),$attempts]);
    $db->prepare("INSERT INTO agent_workflow_actions(id,run_id,owner_user_id,sequence_no,execution_target,
        status,capability_key,action_key,attempt_count) VALUES(?,?,1,1,'cloud','queued',?,?,?)")
        ->execute([$id,$id,$cap,$cap,$attempts]);
};
// Reproduce the DDD queue shape using elapsed seconds only. First 12 were retries.
$ages=[18225,17967,17732,17436,17283,17034,17016,16837,16513,15858,15550,15479,
    15241,14976,14027,13949,13844,13807,13630,13512,13389,13262,13131,13049,12883,12714,12617,12493,12379];
$retryAges=[26,4482,3166,2652,2644,2421,2416,2271,2158,1391,1085,839];
foreach($ages as $i=>$age)$push($i+1,$age,$retryAges[$i]??$age,$i===0?2:(int)isset($retryAges[$i]));
$push(30,4260,4260,0,'tasks');
$push(31,2120,2120,0,'brainstorm');
$push(32,5500,5500,0,'curiosity_analysis');
$open=fn(int $exact=0)=>array_column(vp3_initiative_runtime_runs_v1($db,1,7,$policy,pending:true,claimableOnly:true,exactRun:$exact),'id');
$pending=fn()=>vp3_ob1_assessment_pending_v1($db,$user,$policy,routineOnly:true);
$defer=fn(?array $selection=null)=>vp3_ob1_defer_automatic_v1($db,$user,$policy,$selection);
$claim=fn()=>agent_job_claim_next_v1900($db,$user,'cloud','cloud:u1:test')['run_id']??0;
$waiting=fn()=>vp3_response_waiting_candidate_v1($db)[2]??0;
check(count($open())===25&&array_slice($open(),0,6)===[32,1,30,2,31,3],'Both kinds of overdue work are visible before LIMIT');
check($waiting()===32,'Closed continuation finds the oldest specialist');
check($open(29)===[29],'Exact assignment is retained beyond first page');
check($open()[0]===32,'Read-only diagnostics do not consume a turn');
check(!$defer(['task:1']),'Owner selection is independent');
check($defer()&&$defer(),'Repeated sweeps coalesce');
check((int)$db->query("SELECT count(*) FROM agent_memory_items WHERE json_extract(metadata_json,'$.specialist_source_changed')=1")->fetchColumn()===1,
    'One scoped durable wake');
$checkpoint=$db->query('SELECT * FROM agent_memory_items WHERE id=2')->fetch();
$checkpoint['metadata']=json_decode($checkpoint['metadata_json'],true);
check($checkpoint['last_seen_at']===$previous&&!vp3_initiative_review_recent_v1($db,$checkpoint,$policy),'Deferred inputs remain due');
check((int)$db->query("SELECT count(*) FROM agent_workflow_runs WHERE status='approved'")->fetchColumn()===32,'No queue rewrite');
check($claim()===32,'Cloud next-job claim picks oldest overdue specialist');
check($open()[0]===1&&$waiting()===13,'A successful claim yields to OB1 across both selectors');
check($claim()===13,'Cloud selects first eligible OB1 by retry date');
check($open()[0]===30&&$claim()===30,'Other specialists continue receiving turns');
$db->exec('UPDATE agent_workflow_runs SET work_priority=20 WHERE id=31');
check($claim()===31,'Urgent work keeps its priority');
$db->exec("UPDATE agent_workflow_runs SET status='completed' WHERE id<>1");
check($pending(),'A due retry coalesces');
$db->exec("UPDATE agent_workflow_runs SET next_attempt_at=datetime('now','+120 seconds') WHERE id=1;
    UPDATE agent_workflow_actions SET available_at=datetime('now','+120 seconds') WHERE id=1");
check($pending()&&!$open()&&!$claim()&&!vp3_ob1_assessment_pending_v1($db,$user,$policy),'Backoff coalesces without early dispatch');
$db->exec("UPDATE agent_workflow_runs SET last_error_class='lease_expired' WHERE id=1");
check(!$pending()&&!$open()&&!$claim(),'Recovery preserves backoff while leaving fresh reviews eligible');
$db->exec("UPDATE agent_workflow_runs SET attempt_count=0,last_error_class='' WHERE id=1");
check(!$pending(),'Future new job does not hold up routine reviews');
$db->exec("UPDATE agent_workflow_runs SET attempt_count=2,next_attempt_at=datetime('now','+600 seconds') WHERE id=1");
check(!$pending(),'Long backoff cannot suppress reviews indefinitely');
$db->exec("UPDATE agent_workflow_runs SET next_attempt_at=NULL,pause_requested_at=CURRENT_TIMESTAMP WHERE id=1;
    UPDATE agent_workflow_actions SET available_at=NULL WHERE id=1");
check(!$pending()&&!$open(),'Pause is respected');
$db->exec("UPDATE agent_workflow_runs SET pause_requested_at=NULL WHERE id=1;
    INSERT INTO agent_workflow_action_dependencies VALUES(1,1,2)");
check(!$pending()&&!$open(),'Unresolved dependency does not block a fresh assessment');
$db->exec('DELETE FROM agent_workflow_action_dependencies');
foreach([['selected_assessment_v1'=>true],['report_only'=>'report'],['opportunity_lane'=>'app_suggestions'],
    ['binding'=>['conversation_id'=>42]+$policy],['binding'=>['revision'=>str_repeat('b',32)]+$policy],
    ['binding'=>['screen_enabled'=>true]+$policy]] as $other){
    $db->prepare("UPDATE agent_workflow_runs SET goal=? WHERE id=1")->execute([json_encode($other+['binding'=>$policy])]);
    check(!$pending(),'Do not swallow separate obligations or policies');
}
$db->prepare("UPDATE agent_workflow_runs SET goal=? WHERE id=1")->execute([json_encode(['binding'=>$policy])]);
check($pending()&&$claim()===1&&$pending(),'Active assessment holds one durable wake');
$db->exec("UPDATE agent_workflow_runs SET lease_expires_at=datetime('now','-10 seconds') WHERE id=1");
check(!$pending(),'Expired lease is left for recovery');
$db->exec("UPDATE agent_workflow_runs SET status='completed' WHERE id=1");
check(!$defer(),'New inputs are admitted when the previous review drains');
// One busy role has enough queued work to monopolize either worker window.
// Current runs have server-written stamps. Exercise both generations of stamps.
foreach([false,true] as $legacy){
    $db->legacy=$legacy;
    $db->exec("DELETE FROM agent_workflow_runs; DELETE FROM agent_workflow_actions");
    agent_job_window_v2('initiative-fair-role:1',0);
    agent_job_window_v2('initiative-fair-turn:1',0);
    $roles=array_keys(vp3_specialist_catalog_v1());
    $queue=array_merge(array_fill(0,29,'tasks'),array_diff($roles,['tasks']));
    foreach($queue as $i=>$role){
        $id=$i+100;
        $push($id,5000-$i,5000-$i,0,$role);
        $stamp=$i%2?'$._role_guard_v3.role':'$._specialist_management.id';
        $db->prepare("UPDATE agent_workflow_runs SET goal=json_set(goal,?,?) WHERE id=?")->execute([$stamp,$role,$id]);
    }
    $roleFor=static fn(int $id)=>$queue[$id-100]??'';
    if(!$legacy)check(count(array_unique(array_map($roleFor,$open())))===25,'Each role receives a place before repeated work');
    $seen=[];
    foreach($roles as $_){
        $first=$open()[0];
        check($first===$waiting()&&$first===$claim(),'Open and closed selectors agree for each successful pickup');
        $seen[]=$roleFor($first);
    }
    check(count(array_unique($seen))===28,'All 28 roles served before the second task');
    check($claim()===101,'The busy role retains its next job in age order');
}
echo "OB1 scheduling: $checks checks passed.\n";
