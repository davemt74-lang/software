<?php
declare(strict_types=1);

// Virtual clock for 30–45 minute windows. The SQLite owner fixture allocates
// a unique temporary STONEFELLOW_ROOT and removes its tree on shutdown.
if(PHP_SAPI!=='cli'||function_exists('db')||defined('STONEFELLOW_ROOT'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-push-schema-v1.php';

function window_reject_v10(callable $call,int $code,string $description):void
{
    try{$call();}
    catch(RuntimeException|InvalidArgumentException $error){
        if($error->getCode()!==$code)throw $error;
        scope_check(true,$description);return;
    }
    throw new LogicException($description);
}

[$live,$policy,$scope,$access,$settings]=vp3_ddd_test_scope_v10($pdo,$one,17,170);
$revision=$scope[3];
$t=1700000000;
$begin=static function(string $mode,int $minutes=30)use($t,$scope,$access,$settings):array{
    $state=[];
    vp3_ddd_begin_v10($state,$scope,$access,$settings,$mode,$minutes,$t);
    return $state;
};
foreach(['open','closed'] as $mode){
    $sample=$begin($mode);
    if($mode==='open')foreach([90,180,270] as $gap)vp3_ddd_tick_v10($sample,$t+$gap,'beat',170,17);
    $tick=static function(int $when,string $event,array $info,int $ms=500)use(&$sample,$revision,$t):void{
        vp3_ddd_tick_v10($sample,$t+$when,$event,170,17,$revision,$ms,'initiative.plan',$info);
    };
    $obs=[];
    foreach(array_keys(vp3_specialist_catalog_v1()) as $id)$obs[$id]=['same',85];
    $obs['bogus']=['private material',1];$obs['tasks']=['budget',99];
    $tick(301,'loops',['origin'=>'cron','observations'=>$obs]);
    $tick(301,'jobs',['origin'=>'timer','ok'=>true]);
    $tick(302,'jobs',['origin'=>'timer','ok'=>false]);
    $tick(303,'jobs',['origin'=>'timer','ok'=>true]);
    $r=vp3_ddd_public_v10($sample,$t+304,$settings)['active'];
    scope_check(count($r['service'])===28&&$r['service']['tasks']['budget']===1&&$r['service']['tasks']['max_wait']===99
        &&$r['execution']['timer']===['ok'=>2,'unsuccessful'=>1,'late_ok'=>(int)($mode==='closed'),'started_inside_ok'=>2]
        &&$r['cycle_sources']===['cron'=>1]&&!str_contains(json_encode($r),'private material'),
        "$mode · all specialists, job outcomes, conservative wake boundary and missed service");
}
foreach([['invalid',30],['closed',29],['open',31],['open',46]] as [$mode,$minutes])
    window_reject_v10(static fn()=>$begin($mode,$minutes),422,"Rejected $mode $minutes minutes");

foreach([30,35,40,45] as $minutes){
    $state=$begin('open',$minutes);
    $start=$state['active']['start'];$end=$state['active']['end'];
    scope_check($start===$t+1&&$end===$start+$minutes*60,"Open $minutes minutes starts at next whole second");
    foreach([[$t,170,17,$revision],[$start,171,17,$revision],[$start,170,18,$revision],
        [$start,170,17,str_repeat('z',32)]] as [$now,$chat,$agent,$version])
        vp3_ddd_tick_v10($state,$now,'jobs',$chat,$agent,$version,5000);
    vp3_ddd_tick_v10($state,$start,'sweeps',170,17,$revision,999);
    vp3_ddd_tick_v10($state,$start+1,'loops',170,17,$revision);
    vp3_ddd_tick_v10($state,$start+6,'jobs',170,17,$revision,153);
    vp3_ddd_tick_v10($state,$start+7,'jobs',170,17,$revision,-5);
    for($now=$t+60;$now<$end;$now+=60){
        vp3_ddd_tick_v10($state,$now,'hidden',170,17);
        vp3_ddd_tick_v10($state,$now,'beat',170,17);
    }
    vp3_ddd_tick_v10($state,$end,'jobs',170,17,$revision,900);
    $run=$state['active'];
    scope_check($run['outcome']==='complete'&&$run['beats']===$minutes&&$run['hidden']===$minutes
        &&$run['max_gap']===60,"Hidden connected Chat stays open for $minutes minutes, repeated beats count once");
    scope_check($run['loops']===1&&$run['sweeps']===1&&$run['jobs']===2&&$run['worker_ms']===153
        &&$run['first_worker']===$start&&$run['last_worker']===$start+7&&$run['longest_worker_gap']===5,
        "Only current scoped worker facts inside the $minutes minute window count");
    $closed=$begin('closed',$minutes);
    $armed=vp3_ddd_public_v10($closed,$t,$settings)['active'];
    scope_check($armed['outcome']==='armed'&&$armed['elapsed']===0&&$armed['start']===$t+VP3_DDD_QUIET_V10
        &&!array_intersect_key($armed,array_flip(['chat','agent','revision','settings'])),"Closed $minutes minute timer exposes no binding");
    vp3_ddd_tick_v10($closed,$t+40,'depart',170,17);
    $start=$t+40+VP3_DDD_QUIET_V10;
    $end=$start+$minutes*60;
    vp3_ddd_tick_v10($closed,$start-1,'jobs',170,17,$revision,500);
    vp3_ddd_tick_v10($closed,$start,'jobs',170,17,$revision,100);
    vp3_ddd_tick_v10($closed,$end-1,'loops',170,17,$revision);
    vp3_ddd_tick_v10($closed,$end,'visit',170,17);
    $public=vp3_ddd_public_v10($closed,$end+60,$settings)['active'];
    scope_check($public['start']===$start&&$public['end']===$end&&$public['outcome']==='complete'
        &&$public['elapsed']===$minutes*60&&$public['worker_observed']&&$public['jobs']===1&&$public['loops']===1
        &&$public['worker_ms']===100,"A return at the exact end preserves all $minutes closed minutes and excludes the arming period");
}
$series=$begin('closed');
$series['active']['interval']=900;
foreach([[90,2000,'initiative.plan'],[301,1500,'initiative.prepare'],[305,50,'initiative.plan'],[1205,20,'initiative.prepare']] as [$offset,$ms,$kind])
    vp3_ddd_tick_v10($series,$t+$offset,'jobs',170,17,$revision,$ms,$kind);
vp3_ddd_tick_v10($series,$t+1400,'loops',170,17,$revision);
$stats=vp3_ddd_public_v10($series,$t+1890,$settings)['active'];
scope_check($stats['carry_in']===1&&$stats['series']['late_jobs']['count']===2&&$stats['series']['late_jobs']['regular'],
    'Boundary-spanning jobs stay outside the later worker evidence');
scope_check($stats['plan_jobs']===2&&$stats['prepare_jobs']===2&&$stats['series']['loops']['gap']===1310
    &&$stats['series']['jobs']['gap']===900,'Cycle and job gaps include boundaries without sweep inflation');
unset($series['active']['series']);
scope_check(!isset(vp3_ddd_public_v10($series,$t+1890,$settings)['active']['series']),'Older samples never invent timing evidence');
$gap=$begin('open');
vp3_ddd_tick_v10($gap,$t+60,'beat',171,17);
vp3_ddd_tick_v10($gap,$t+61,'hidden',170,18);
vp3_ddd_tick_v10($gap,$t+VP3_DDD_GAP_V10,'clock');
scope_check($gap['active']['beats']===0&&$gap['active']['outcome']==='running','Other Agent and Chat never extend presence, exact gap remains valid');
vp3_ddd_tick_v10($gap,$t+VP3_DDD_GAP_V10+1,'beat',170,17);
scope_check($gap['active']['reason']==='heartbeat_gap'&&$gap['active']['end']===$t+1,'Late heartbeat cannot repair an unobserved interval');
$gap=$begin('open');
vp3_ddd_tick_v10($gap,$gap['active']['end']+30,'clock');
scope_check($gap['active']['outcome']==='interrupted','End-of-window check cannot certify a disconnected tab');
$arm=$begin('closed');
for($dt=30;$dt<=VP3_DDD_ARM_V10;$dt+=30)vp3_ddd_tick_v10($arm,$t+$dt,'hidden',170,17);
scope_check($arm['active']['reason']==='chat_still_open','An always-connected hidden page cannot arm a closed test indefinitely');
foreach(['visit','beat','hidden','depart'] as $event){
    $early=$begin('closed');
    $cut=$early['active']['start']+90;
    $early['active']['sampled']=$cut-1;
    $early['active']['metrics']=['totals'=>['events'=>3]];
    vp3_ddd_tick_v10($early,$cut,$event,170,17);
    vp3_ddd_tick_v10($early,$cut,'jobs',170,17,$revision,87);
    scope_check($early['active']['reason']==='chat_returned'&&$early['active']['end']===$cut&&$early['active']['jobs']===0
        &&!isset($early['active']['sampled'])&&!isset($early['active']['metrics']),"Early $event ends closed measurement before activity resumes");
}

// Real storage, authority checks and SQL aggregation. Only the fixture creates
// the optional schemas. Every test-control request runs against read-only SQL.
vp3_main_push_install_v1($pdo);
$pdo->exec('CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
    run_id INTEGER,specialist_key TEXT,service_key TEXT,service_job_key TEXT,source TEXT,service_status TEXT,usage_known INTEGER,
    total_tokens INTEGER,cost_currency TEXT,estimated_cost_micros INTEGER,latency_ms INTEGER,created_at TEXT)');
$control=static function(string $action='status',string $mode='',int $minutes=0,string $id='',int $agent=17,int $chat=170,
    ?array $principal=null)use($one,$pdo):array{
    $user=$principal??$one;
    $pdo->exec('PRAGMA query_only=ON');
    try{
        return vp3_initiative_in_scope_v1($user,$agent,
            static fn()=>vp3_ddd_tests_v10($pdo,$user,$agent,$chat,$action,$mode,$minutes,$id));
    }finally{$pdo->exec('PRAGMA query_only=OFF');}
};
$store=static fn(callable $work)=>vp3_ddd_store_v10(1,$work,true);
$load=static fn()=>vp3_ddd_store_v10(1,static fn($state)=>$state);
$file=vp3_ddd_path_v10(1).'.json';
$empty=$control();
scope_check(!$empty['active']&&!$empty['comparable']&&!(array)$empty['runs']&&!file_exists($file),'No test means no file or evidence');
window_reject_v10(static fn()=>$control(chat:171),403,'Unlinked private conversation rejected before reading stored reports');
$first=$control('start','open',30);
$id=$first['active']['id'];
scope_check(strlen($id)===24&&is_file($file)&&(fileperms($file)&0777)===0600,'Start publishes an owner-private file and test ID');
window_reject_v10(static fn()=>$control('start','closed',45),409,'Concurrent start fails without replacing current run');
window_reject_v10(static fn()=>$control('cancel',id:str_repeat('0',24)),409,'A stale tab cannot cancel another test');
window_reject_v10(static fn()=>$control('start','open',30,agent:18,chat:180),409,'Another Agent cannot overwrite an active test');
$other=$control(agent:19,chat:190,principal:$two);
scope_check(!$other['active']&&!(array)$other['runs']&&!file_exists(vp3_ddd_path_v10(2).'.json'),'A different owner receives no test metadata');
$cancel=$control('cancel',id:$id);
scope_check(!$cancel['active']&&$cancel['last_issue']==='cancelled','An exact active ID can cancel its own test');

// Preserve the production-generated ID and scope, replacing only times.
// All window transitions still run through the production clock reducer.
$backdate=static function(int $start,bool $worker=true,bool $connected=true)use($store,$revision):void{
    $store(static function(array &$state)use($start,$worker,$connected,$revision){
        $r=&$state['active'];
        $open=$r['mode']==='open';
        $r['start']=$start;$r['end']=$start+$r['minutes']*60;
        $r['last_chat']=$r['requested']=$start-($open?1:VP3_DDD_QUIET_V10);
        if($worker)vp3_ddd_tick_v10($state,$start,'loops',170,17,$revision);
        if($connected&&$open)for($now=$start+50;$now<min(time(),$r['end']);$now+=60)
            vp3_ddd_tick_v10($state,$now,'beat',170,17);
    });
};
$connected=$control('start','closed',30);
$backdate(time()-200,worker:false);
$pass=vp3_agent_loop_pass_v1($pdo,$one,$binding,time(),'timer');
$captured=$load()['active'];
scope_check($pass['state']==='complete'&&$pass['roles']===29&&$captured['loops']===1
    &&$captured['first_worker']>=$captured['start']&&$captured['last_worker']<$captured['end'],
    'A real CLI timer pass records one worker observation after committing its 29-role checkpoint');
$control('cancel',id:$connected['active']['id']);
$anchor=time();$starts=['open'=>$anchor-3900,'closed'=>$anchor-2000];
$epoch=vp3_role_epoch_v3($one,'tasks',vp3_specialist_cycle_access_v1($pdo,$one)['tasks']);
$receipt=static function(int $at,string $name)use($pdo,$scope,$epoch):void{
    vp3_role_record_v3($pdo,$scope,'tasks','inspection',$name,$epoch,hash('sha256',$name),'ready',1,$at,$at,$at+86400);
};
foreach($starts as $mode=>$start){
    $receipt($start,$mode.' first');$receipt($start+1799,$mode.' last');$receipt($start+1800,$mode.' excluded');
    $begun=$control('start',$mode,30);
    $backdate($start);
    $report=$control();
    $row=$report['runs']->$mode;
    scope_check(!$report['active']&&$row['outcome']==='complete'&&$row['id']===$begun['active']['id']
        &&$row['start']===$start&&$row['end']===$start+1800&&$row['metrics']['start']===$row['start']
        &&$row['metrics']['end']===$row['end'],"Late status freezes the original $mode window without extending it");
    scope_check(!$row['metrics']['partial']&&count($row['metrics']['roles'])===29
        &&$row['metrics']['roles']['tasks']['inspections']===2,"$mode SQL capture includes start and last second, excludes exact end");
}
scope_check($report['comparable'],'Full matched durations and worker evidence enable a comparison');
$pair=$load();$openId=$pair['runs']['open']['id'];$closedId=$pair['runs']['closed']['id'];
$visits=$pair;
$visits['active']=$visits['runs']['closed'];
$worker=&$visits['active'];
$worker['outcome']='running';$worker['interval']=300;
foreach(['loops','sweeps','jobs','first_progress','last_progress','longest_progress_gap','first_worker','last_worker'] as $field)$worker[$field]=0;
$workerStart=$worker['start'];
$observe=static function()use(&$visits,$anchor,$settings):array{
    $copy=$visits;
    $copy['runs']['closed']=array_replace($visits['active'],['outcome'=>'complete']);
    unset($copy['active']);
    return vp3_ddd_public_v10($copy,$anchor,$settings);
};
vp3_ddd_tick_v10($visits,$workerStart+10,'sweeps',0,17);
scope_check(!$observe()['comparable']&&$observe()['runs']->closed['worker_observed']&&!$observe()['runs']->closed['worker_progress'],
    'A single owner visit cannot establish independent execution');
vp3_ddd_tick_v10($visits,$workerStart+11,'jobs',0,17,'',123);
scope_check(!$observe()['comparable']&&$observe()['runs']->closed['jobs']===0,'An unbound job cannot certify independent progress');
vp3_ddd_tick_v10($visits,$workerStart+15,'loops',170,17,$revision);
scope_check($observe()['comparable']&&!$observe()['runs']->closed['regular_progress']
    &&$observe()['runs']->closed['progress_gap']===1785,'One scoped cycle qualifies for comparison while silence at the end remains visible');
for($sec=315;$sec<1800;$sec+=300)vp3_ddd_tick_v10($visits,$workerStart+$sec,'jobs',170,17,$revision,80);
scope_check($observe()['runs']->closed['regular_progress']&&$observe()['runs']->closed['progress_gap']===300,
    'Scoped cycles and timed jobs establish cadence across a full window');
$legacy=$pair;unset($legacy['runs']['closed']['first_progress'],$legacy['runs']['closed']['last_progress'],$legacy['runs']['closed']['interval']);
$prior=vp3_ddd_public_v10($legacy,$anchor,$settings);
scope_check($prior['comparable']&&$prior['runs']->closed['progress_gap']===null,'A pre-upgrade checkpoint retains its cycle count without inventing cadence');
$receipt($starts['open']+20,'inserted after freeze');
scope_check((array)$control()['runs']===(array)$report['runs'],'Frozen reports never recompute from late inserts');
foreach([['closed','first_worker',0],['open','beats',0],['closed','minutes',45],['open','outcome','interrupted']] as [$mode,$field,$value]){
    $different=$pair;$different['runs'][$mode][$field]=$value;
    scope_check(!vp3_ddd_public_v10($different,$anchor,$settings)['comparable'],"Invalid $mode $field blocks comparison");
}
$different=$pair;$different['runs']['open']['metrics']['partial']=true;
scope_check(!vp3_ddd_public_v10($different,$anchor,$settings)['comparable']
    &&!vp3_ddd_public_v10($pair,$anchor,str_repeat('e',64))['comparable'],'Partial metrics or settings mismatch disable comparison');
$directory=STONEFELLOW_ROOT.'/private/runtime-v125/workers';
vp3_worker_interval_save_v1($directory,'5','',false);
$scopeChange=$control();
scope_check(!$scopeChange['comparable']&&!$scopeChange['runs']->closed['settings_match']
    &&!$scopeChange['runs']->open['settings_match'],'A real interval change invalidates both comparison settings');
unlink($directory.'/worker-interval-v1.json');
scope_check($control()['comparable'],'Restoring the isolated settings leaves the frozen comparison intact');
scope_check(!(array)$control(agent:18,chat:180)['runs'],'Same owner with another Agent cannot read the pair');
window_reject_v10(static fn()=>$control('start','open',30),409,'Retest requires the retained result ID');
window_reject_v10(static fn()=>$control('start','open',30,$closedId),409,'The ID of the other mode cannot authorize replacement');
$running=$control('start','open',45,$openId);
$backdate(time()-90);
$progress=$control()['active'];
scope_check($progress['outcome']==='running'&&$progress['metrics']['end']===$progress['sampled']
    &&$progress['metrics']['end']<$progress['end']&&$progress['beats']>0,'Live status samples only elapsed time');
scope_check($control()['active']['sampled']===$progress['sampled'],'Immediate refresh reuses the bounded sample');
$cancel=$control('cancel',id:$running['active']['id']);
scope_check((array)$cancel['runs']===(array)$report['runs'],'Cancelling a retest preserves both recorded reports');
$control('start','open',30,$openId);
$backdate(time()-300,connected:false);
$failed=$control();
scope_check(!$failed['active']&&$failed['last_issue']==='heartbeat_gap'&&$failed['runs']->open['id']===$openId,
    'Expired open presence invalidates a retest and keeps the previous valid open report');
$control('start','closed',30,$closedId);
$backdate(time()-300);
vp3_ddd_observe_v10(1,'visit',170,17);
$failed=$control();
scope_check(!$failed['active']&&$failed['last_issue']==='chat_returned'&&$failed['runs']->closed['id']===$closedId,
    'A real return signal invalidates the running closed test before it can replace a prior report');
$running=$control('start','closed',30,$closedId);
$backdate(time()-300);
scope_check($control('cancel',id:$running['active']['id'])['last_issue']==='cancelled','A closed run can be cancelled after arming');
$control('start','closed',30,$closedId);
$backdate($starts['closed'],worker:false);
$replacement=$control();
scope_check(!$replacement['comparable']&&!$replacement['runs']->closed['worker_observed']
    &&$replacement['runs']->closed['id']!==$closedId&&$replacement['runs']->open['id']===$openId,
    'A worker-silent closed interval replaces only itself and cannot certify a comparison');
window_reject_v10(static fn()=>$control('start','closed',30,$closedId),409,'Retired result ID cannot start a second retest');
$control('start','open',30,$openId);
$backdate(time()-90000,connected:false);
$store(static function(array &$state){
    foreach($state['runs'] as &$run){$run['start']-=90000;$run['end']-=90000;}
});
$expired=$control();
scope_check(!$expired['active']&&!(array)$expired['runs']&&$expired['last_issue']==='history_expired','Expired active and retained reports leave no visible history');
$control('start','closed',30);
$backdate(time()-90000);
$moved=$control('start','open',30,agent:18,chat:180);
scope_check($moved['active']['mode']==='open'&&!(array)$moved['runs'],'An expired test on another Agent never blocks a fresh start');
$control('cancel',id:$moved['active']['id'],agent:18,chat:180);
$control('start','open',30);
$management=vp3_specialist_management_state_v1($pdo,$one);
vp3_specialist_management_update_v1($pdo,$one,'tasks',$management['revision'],['enabled'=>false]);
$changed=$control();
scope_check(!$changed['active']&&!(array)$changed['runs']&&$changed['last_issue']==='access_changed',
    'An active grant change invalidates the window before publishing any metrics');
echo "PASS DDD windows · $checks checks, simulated time and isolated SQLite.\n";
