<?php
declare(strict_types=1);

// Run the actual CLI cycle with fake service boundaries and real file locks.
// Direct all its bootstrap includes to a disposable directory. No account,
// production worker configuration or outbound transport is opened.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_CLOUD_RUNNER_DEFINITIONS_ONLY',true);
$dir=sys_get_temp_dir().'/vp3-minute-review-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
mkdir($dir.'/includes',0700);
function agent_runtime_v125_dir(string $name):string{return $GLOBALS['dir'];}
function agent_runtime_v125_trace(string $name,array $details):void{throw new LogicException($name.json_encode($details));}
function agent_brain_schema_ready():bool{return true;}
function agent_job_engine_schema_ready_v1900(PDO $db):bool{return true;}
function agent_job_control_ready_v1900(PDO $db):bool{return false;}
function table_exists(string $name):bool{return false;}
function agent_worker_health_observe_v1(...$data):void{}
function request_performance_poll_transaction_v1(PDO $db,callable $operation):void{$operation();}
function vp3_initiative_followup_worker_maintenance_v1(PDO $db,int $limit):array{
    $GLOBALS['order'][]='reminders';
    return [];
}
function vp3_initiative_sweep_v1(PDO $db,int $limit,bool $reviewsOnly=false):array{
    $GLOBALS['order'][]=$reviewsOnly?'reviews':'planner';
    return ['failed'=>0];
}
function vp3_initiative_delivery_sweep_v1(PDO $db,int $limit):int{
    $GLOBALS['order'][]='replies';
    return 0;
}
function agent_job_window_v2(string $key,?int $next=null):int{
    static $window=[];
    $previous=$window[$key]??0;
    if($next!==null)$window[$key]=$next;
    return $previous;
}
function agent_job_fair_owners_v2(...$args):array{return [['owner_user_id'=>1]];}
function agent_cognitive_loop_v310_user(int $id):array{return ['id'=>$id];}
function agent_worker_cloud_execute_once_v1910(PDO $db,array $user,int $limit,?callable $authorize,?array $only=null,?string &$role=null,?int &$age=null):array{
    $age=($only===null?12:87);
    if(in_array($GLOBALS['scenario'],['extra','overlap'],true)){
        if($only===null)$role='tasks';
        else{
            if(in_array('tasks',$only,true))throw new LogicException('Duplicate role admitted');
            $role=in_array('gmail',$only,true)?'gmail':'planning';
            if(!in_array($role,$only,true))throw new LogicException('Wrong role');
        }
        $GLOBALS['order'][]=$role;
        if($authorize)$authorize();
        return ['reason'=>'completed','ok'=>true];
    }
    $GLOBALS['order'][]='dispatch';
    if($authorize)$authorize();
    if($GLOBALS['scenario']==='yield')$GLOBALS['rival']=agent_worker_runner_lock_v1910('cloud');
    return ['reason'=>'completed','ok'=>true];
}
function vp3_specialist_minute_v8(PDO $db,int $limit,array &$counts):void{
    if($limit>3||$db->inTransaction()||!in_array('released',$GLOBALS['order'],true))throw new LogicException('Short lock still held');
    $GLOBALS['order'][]='decisions';
}
try{
    foreach(['agent-worker-health-v1','bootstrap','agent-job-worker-v1900','agent-worker-cloud-v1910','cloud-mission-schedules-v1',
        'agent-initiative-v1','request-performance','agent-initiative-followups-v1','specialist-events-v1'] as $file)
        file_put_contents($dir.'/includes/'.$file.'.php',"<?php\n");
    copy(dirname(__DIR__).'/agent-worker-v1910.php',$dir.'/worker.php');
    foreach(['agent-initiative-fairness-v1','fitness-client-v1','agent-specialist-catalog-v1'] as $module)
        copy(dirname(__DIR__).'/includes/'.$module.'.php',$dir.'/includes/'.$module.'.php');
    require $dir.'/worker.php';
    $db=new PDO('sqlite::memory:');
    $db->sqliteCreateFunction('UTC_TIMESTAMP',static fn()=>gmdate('Y-m-d H:i:s'));
    $db->exec("CREATE TABLE agent_workflow_runs(owner_user_id INTEGER,source_kind TEXT,capability_key TEXT,
        execution_target TEXT,status TEXT,goal TEXT,lease_expires_at TEXT)");
    foreach([
        'extra'=>['planner','decisions','tasks','gmail','planning','decisions','replies'],
        'normal'=>['planner','decisions','dispatch','decisions','replies'],
        'busy'=>['planner','decisions'],
        'planning'=>['reviews','decisions','dispatch','decisions'],
        'yield'=>['planner','decisions','dispatch','decisions']
    ] as $scenario=>$expected){
        $order=[];$rival=null;
        if(in_array($scenario,['busy','planning'],true))$rival=agent_worker_runner_lock_v1910($scenario==='busy'?'cloud':'initiative');
        $cycle=agent_worker_runner_cycle_v1910($db,'minute',12,static function()use(&$order){$order[]='released';});
        if(is_resource($rival))fclose($rival);
        if($cycle['failed']||$order!==['reminders','released',...$expected])throw new LogicException("$scenario ".json_encode($order));
        if($scenario==='extra'&&($cycle['independent_claims']!==2||$cycle['cloud_completed']!==3))throw new LogicException('Counts');
        echo "PASS minute cycle $scenario\n";
    }
    $start=123_000_000_000;
    foreach([[0,8,2],[1,9,2],[7,15,2],[8,16,1],[15,23,1],[21,25,1],[25,25,0],[45,25,0]] as [$elapsed,$until,$budget]){
        $actual=agent_worker_admission_v11($start,$start+$elapsed*1_000_000_000);
        if($actual!==[$start+$until*1_000_000_000,$budget])throw new LogicException('Wrong admission window');
    }
    foreach([91,12,54,91] as $owner){
        $pick=agent_worker_primary_order_v30([91,12,54]);
        if($pick[0]!==$owner||count(array_unique($pick))!==3)throw new LogicException('Slow owner rotation failed');
        agent_worker_primary_yield_v30(count($pick),1);
    }
    echo "PASS repeated interruptions rotate the first admitted owner\n";
    $owners=[91=>['tasks'],12=>['gmail'],54=>['ob1']];
    foreach([91,12,54,91] as $owner){
        $pick=agent_worker_independent_order_v11($owners);
        if(array_key_first($pick)!==$owner||$pick!=$owners)throw new LogicException('Skipped owner or lost exclusion');
    }
    $order=[];$scenario='extra';$short=agent_worker_runner_lock_v1910('cloud');
    $stats=['cloud_completed'=>0,'failed'=>0];
    [$until,$slots]=agent_worker_admission_v11(hrtime(true)-12_000_000_000,hrtime(true));
    agent_worker_independent_rounds_v9($db,$short,[1=>['tasks']],$until,$stats,$slots);
    if($order!==['gmail']||$stats['independent_claims']!==1||$stats['oldest_claim_seconds']!==87||
        $stats['role_claims']!==1||$stats['independent_stop']!=='limit')throw new LogicException('Slow primary starved the second role');
    $db->beginTransaction();
    agent_worker_independent_rounds_v9($db,$short,[1=>['tasks']],$until,$stats);
    $db->rollBack();
    if($order!==['gmail']||$stats['independent_stop']!=='transaction')throw new LogicException('Dispatched during a transaction');
    fclose($short);
    echo "PASS admission deadlines, bounded extra turn, preserved exclusions, age, transactions and owner rotation\n";
    $scenario='overlap';
    $yielded=false;
    $order=[];
    $runner=agent_worker_runner_lock_v1910('cloud');
    $stats=['failed'=>0,'cloud_completed'=>0];
    $db->prepare("INSERT INTO agent_workflow_runs VALUES(1,'agent_initiative','initiative.prepare','cloud',
        'executing',?,datetime('now','+1 minute'))")->execute([json_encode(['_specialist_management'=>['id'=>'tasks']])]);
    agent_worker_runner_dispatch_v2(1,$runner,static function($authorized)use($db,&$stats){
        $authorized();
        $second=agent_worker_runner_lock_v1910('cloud');
        if(!$second)throw new LogicException('Runner did not yield');
        agent_worker_independent_rounds_v9($db,$second,[1=>[]],hrtime(true)-1,$stats);
        if($GLOBALS['order'])throw new LogicException('Budget overrun');
        agent_worker_independent_rounds_v9($db,$second,[1=>[]],hrtime(true)+2_000_000_000,$stats);
        fclose($second);
        return [];
    },$yielded);
    if($yielded||$order!==['gmail','planning']||empty($stats['independent_overlap'])||$stats['independent_claims']!==2)
        throw new LogicException('Independent overlap '.json_encode([$stats,$order]));
    fclose($runner);
    echo "PASS slow Tasks lease allows exactly two other roles within the dispatch budget\n";
}finally{
    foreach(glob($dir.'/includes/*') as $file)unlink($file);
    rmdir($dir.'/includes');
    foreach(glob($dir.'/*') as $file)unlink($file);
    rmdir($dir);
}
