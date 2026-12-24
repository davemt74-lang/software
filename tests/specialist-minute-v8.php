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
function agent_job_fair_owners_v2(...$args):array{return [['owner_user_id'=>1]];}
function agent_cognitive_loop_v310_user(int $id):array{return ['id'=>$id];}
function agent_worker_cloud_execute_once_v1910(PDO $db,array $user,int $limit,?callable $authorize):array{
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
    require $dir.'/worker.php';
    $db=new PDO('sqlite::memory:');
    foreach([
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
        echo "PASS minute cycle $scenario\n";
    }
}finally{
    foreach(glob($dir.'/includes/*') as $file)unlink($file);
    rmdir($dir.'/includes');
    foreach(glob($dir.'/*') as $file)unlink($file);
    rmdir($dir);
}
