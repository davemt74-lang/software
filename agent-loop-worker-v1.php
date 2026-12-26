<?php
declare(strict_types=1);

// One disposable CLI child. The local clock owns cadence and termination.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(array_slice($argv??[],1)!==['--timer'])exit(2);
try{
    require_once __DIR__.'/includes/agent-worker-interval-v1.php';
    $workerDirectory=__DIR__.'/private/runtime-v125/workers';
    $preference=vp3_worker_interval_read_v1($workerDirectory);
    if(!$preference||!($preference['timer']??true))exit;
    // Use the persisted-state bootstrap. Keep the normal access gates, skip
    // request housekeeping and the unrelated shutdown queue on every tick.
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
    require_once __DIR__.'/includes/bootstrap.php';
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    require_once __DIR__.'/includes/agent-job-worker-v1900.php';
    require_once __DIR__.'/includes/agent-initiative-v1.php';
    require_once __DIR__.'/includes/agent-loop-v1.php';
    require_once __DIR__.'/includes/agent-loop-runner-v1.php';
    vp3_agent_loop_run_v1(db(),'timer',$workerDirectory);
}catch(Throwable){
    error_log('Agent loop worker unavailable.');
    exit(1);
}
