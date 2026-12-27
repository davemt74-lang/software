<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ob1-management-v1.php';
require_once dirname(__DIR__).'/includes/ob1-management-history-v1.php';
require_once dirname(__DIR__).'/includes/ob1-management-rules-v1.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-metrics-v1.php';
[$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($pdo,$one,$binding);
$now=time();
$labels=vp3_prod_roles_v1();
$coverage=['since'=>$now-86400,'last'=>$now,'eligible'=>array_keys($epochs),'issues'=>[],'partial'=>false];
$base=['scope'=>$scope,'exchanges'=>[]];
$rows=[];
foreach($epochs as $id=>$epoch){
    $base['roles'][$id]=array_replace(vp3_loop_role_v1($epoch),['coverage'=>'ready','found'=>1,'proof'=>'revision']);
    $rows[$id]=['attempt_epoch'=>$now-60];
}
$checked=$silent=0;
foreach(VP3_LOOP_LINKS_V1 as $role=>$partners){
    $loop=$base;
    $events=[];
    for($i=0;$i<3;$i++){
        $v=$i?'history'.$i:'revision';
        $source=vp3_prod_id_v1($scope,'revision',$role,vp3_role_hash_v3([$scope,$role,$v]));
        $id=vp3_prod_id_v1($scope,'finding',$role,$v);
        $events[]=['kind'=>'finding','role'=>$role,'at'=>$now-4200-$i,'id'=>$id,'source'=>$source];
    }
    $state=['scope'=>$scope,'epochs'=>$epochs,'cadence'=>120];
    $target=$events[0];
    $evaluate=static function()use(&$loop,&$events,$labels,$now,$coverage){
        $metrics=vp3_prod_metrics_v1($events,$labels,$now-86400,$now,$coverage);
        $decision=vp3_mgmt_rules_v1($loop,$events,$metrics,[],$now);
        return array_column($decision['plans'],null,'code')['isolated'];
    };
    $first=$evaluate();
    $run=static function($plan,$at)use(&$loop,&$state,&$events,$rows,$pdo){
        $state=vp3_mgmt_apply_v1($pdo,$loop,$state,[$plan],array_column($events,null,'id'),[],$rows,$at);
    };
    $run($first,$now-10);
    $sent=reset($state['records']);
    $events[]=['id'=>$sent['link'],'kind'=>'handoff','role'=>$first['peer'],'from'=>$role,'status'=>'unavailable',
        'source'=>$target['source'],'at'=>$now-9,'start'=>$now-10];
    $state=vp3_mgmt_reconcile_v1($state,$events,$now-8,true);
    $record=$state['records'][$sent['id']];
    if($record['status']!=='failed'||!$record['proof'])throw new RuntimeException("No failure proof for $role");
    $loop['exchanges'][array_key_first($loop['exchanges'])]['completed']=$now-9;
    $loop['failed_routes'][$role][$first['peer']][$target['source']]=true;
    $events[]=['id'=>vp3_prod_id_v1($scope,'unrelated',$role),'kind'=>'handoff','from'=>$role,
        'role'=>$first['peer'],'status'=>'changed','at'=>$now-7];
    $other=$evaluate();
    if($other['peer']===$first['peer']||!isset($partners[$other['peer']]))throw new RuntimeException("No alternative for $role");
    $run($other,$now-6);
    $run($other,$now-5);
    $run($first,$now-4);
    if(count($loop['exchanges'])!==2||count($state['records'])!==2||end($state['records'])['status']!=='active')
        throw new RuntimeException("Alternative missing or replayed for $role");
    // A missed response is not a proven failure. A later complete pass
    // may move only its still-open private request to an eligible alternative.
    $loop=$base;
    $state=['scope'=>$scope,'epochs'=>$epochs,'cadence'=>120,'partial'=>true];
    $run($first,$now-3700);
    $request=reset($state['records']);
    $oldKey=array_key_first($loop['exchanges']);
    $state=vp3_mgmt_reconcile_v1($state,[],$now-1,false);
    $run($other,$now);
    scope_check(count($loop['exchanges'])===1&&$state['records'][$request['id']]['status']==='expired',
        "$role has no reassignment on incomplete evidence");
    $state['partial']=false;
    $loop['roles'][$role]['proof']='newer';
    $run($other,$now);
    if(count($loop['exchanges'])!==1)throw new RuntimeException("Stale private request for $role");
    $loop['roles'][$role]['proof']='revision';
    $run($other,$now);
    $run($other,$now+1);
    if(count($loop['exchanges'])!==2||$loop['exchanges'][$oldKey]['outcome']!=='withdrawn'
        ||$state['records'][$request['id']]['status']!=='expired'||!empty($state['records'][$request['id']]['proof'])
        ||end($state['records'])['status']!=='active')throw new RuntimeException("Silent route failed for $role");
    ++$silent;
    $checked++;
}
scope_check($checked===28,'28 failed requests select and dispatch a different authorized reviewer exactly once despite unrelated scans');
scope_check($silent===28,'28 silent private consultations rerouted without failure credit or duplicate work');
