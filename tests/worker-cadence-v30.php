<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
$root=dirname(__DIR__).'/includes/';
foreach(['agent-specialist-catalog-v1','agent-specialist-review-v2','agent-loop-v1',
    'agent-worker-interval-v1','ddd-windows-v10'] as $file)require_once $root.$file.'.php';

function cadence_check(bool $ok,string $name):void{
    if(!$ok)throw new RuntimeException($name);
    echo "PASS $name\n";
}
$roles=array_fill_keys(array_keys(vp3_specialist_catalog_v1()),[]);
$epochs=array_fill_keys(array_keys($roles),'fixture');
$now=1_800_000_000;
foreach(['timer','cron'] as $origin){
    foreach([60=>30,300=>6,900=>2] as $seconds=>$expected){
        $clock=['started'=>0,'via'=>$origin,'seconds'=>$seconds];
        $window=['start'=>$now,'end'=>$now+1800,'expected'=>['ob1'=>[]]+$roles];
        for($at=$now;$at<$now+1800;$at+=($origin==='timer'?10:60)){
            if(!vp3_worker_due_v1($clock,$at,$origin))continue;
            $clock['started']=$at;
            vp3_ddd_dispatch_record_v30($window,$at,['stage'=>'turn','role'=>'ob1','origin'=>$origin,'interval_seconds'=>$seconds]);
        }
        $record=$window['dispatch_clock'][$origin];
        cadence_check($record['turns']===$expected&&empty($window['dispatch'])
            &&$record['interval']===$seconds&&$record['last']===$now+1800-$seconds,
            "$origin schedule of $seconds s gives $expected planning turns and no inferred provider calls");
    }
    // Only the first slice fits. Keep a steady stream of three higher
    // priority roles alongside all 25 quieter roles in every iteration.
    $state=['roles'=>$roles];
    $rows=[];
    foreach($roles as $id=>$_){
        $rows[$id]=['stamp'=>'test','attempt_epoch'=>$now-300,'next_review_epoch'=>$now-5,'coverage'=>'ready'];
    }
    $served=[];
    $priority=array_slice($roles,0,3,true);
    $repeated=false;
    for($i=0;$i<10;$i++){
        $at=$now+60*$i;
        foreach($priority as $id=>$_)$state['management']['priority'][$id]=['at'=>$at,'until'=>$at+59];
        $due=vp3_loop_targets_v1($state,$rows,$epochs,[],$at);
        $offered=array_slice($due,0,VP3_REVIEW_BATCH_V2,true);
        $times=[];
        foreach($due as $id=>$_)$times[$id]=$state['roles'][$id]['unserved_since']??$at;
        vp3_loop_debt_v30($state['roles'],$times,$offered,$offered,$offered);
        foreach($offered as $id=>$_){
            $rows[$id]['attempt_epoch']=$at;
            $served[$id]=true;
        }
        foreach($state['roles'] as $id=>$role){
            if(($role['budget_skips']??0)>1&&$role['unserved_since']===$now)$repeated=true;
        }
    }
    cadence_check(count($served)===28&&$repeated,"$origin carries skipped work and serves all 28 under repeated short budgets");
    $denied=array_key_first($roles);
    $rows[$denied]['lease_until']=$now+1200;
    $state['roles'][$denied]['unserved_since']=$now+560;
    cadence_check(!isset(vp3_loop_targets_v1($state,$rows,$epochs,[],$now+600)[$denied]),
        "$origin cannot use carried work to override a live lease");
}
