<?php
declare(strict_types=1);

// Disposable native worker, private owner and two-agent fixture.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-v1.php';

[$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($pdo,$one,$binding);
$report=static fn($hours=24,$cid=170)=>vp3_prod_report_v1($pdo,$one,17,$cid,$hours,time());
$empty=$report();
scope_check(in_array('awaiting_checkpoint',$empty['coverage']['issues'],true)&&!$empty['warnings'],'No false all-clear or empty-history warnings before first pass');
$before=scope_messages();
$pass=vp3_agent_loop_pass_v1($pdo,$one,$binding,time(),'timer');
$first=$report();
scope_check($pass['state']==='complete'&&$pass['productivity']==='partial'&&in_array('usage_history',$first['coverage']['issues'],true)
    &&count($first['roles'])===29&&$first['team']['checks']===29,'Missing cost source leaves all 29 registered roles and native checks visible');
$state=vp3_loop_load_v1($pdo,$scope,$epochs);
scope_check(vp3_prod_capture_v1($pdo,$live,$binding,$scope,$grants,$epochs,[],$state)==='current','Replayed worker turn cannot double count changes');
foreach([[24,171,403],[2,170,422]] as [$hours,$cid,$expected]){
    try{$report($hours,$cid);throw new LogicException('Unexpected scope or duration');}
    catch(RuntimeException|InvalidArgumentException $e){scope_check($e->getCode()===$expected,'Rejected unrelated conversation or unsupported time window');}
}
$pdo->exec('PRAGMA query_only=ON');
$again=$report();
scope_check($again['team']===$first['team']&&$before===scope_messages(),'Dashboard refresh is read-only and has no delivery effects');
$pdo->exec('PRAGMA query_only=OFF');
$now=$state['at'];$slot=intdiv($now,VP3_PROD_SLOT_V1);
$older=$slot-1;
$id=vp3_prod_id_v1($scope,'fixture');
$past=$now-18000;
$event=['id'=>$id,'kind'=>'outcome','at'=>$past,'role'=>'gmail','contributors'=>['research'],
    'status'=>'completed','prompt'=>'NEVER-PUBLISH-THIS-CONTENT','source'=>'customer address'];
$safe=vp3_prod_event_v1($event,$epochs);
scope_check(!isset($safe['source'],$safe['prompt'])&&$safe['contributors']===['research'],'Receipt metadata excludes raw content and invalid source keys');
$store=static function(int $place,array $block)use($one,$scope):void{
    $record=['scope'=>$scope,'conversation_id'=>170,'slot'=>$place,'history'=>vp3_prod_pack_v1($block)];
    if(agent_brain_v122_upsert_system_memory($one,'initiative_sweep',vp3_prod_key_v1($place),'Test period.',$record)<1)
        throw new RuntimeException('Could not write fixture history.');
};
$write=static function($when,$count,$events=[])use($store,$epochs):void{
    $store(intdiv($when,VP3_PROD_SLOT_V1),['began'=>$when,'at'=>$when,'epochs'=>$epochs,'events'=>$events,
        'issues'=>[],'minutes'=>[$when=>['gmail'=>[$when,$count,1]]]]);
};
$write($past,2,[$id=>$event]);
$write($now-48*3600,4,[$id=>array_replace($event,['at'=>$now-48*3600])]);
$write($now-12*86400,8);
// Rotating slots must never mistake a record from the previous ring for one
// with an identical storage key in the requested window.
$write($now-(VP3_PROD_RING_V1+3)*VP3_PROD_SLOT_V1,64);
foreach([1=>1,24=>3,168=>7,720=>15] as $hours=>$count){
    $v=$report($hours);
    scope_check($v['roles']['gmail']['checks']===$count&&!str_contains(json_encode($v),'NEVER-PUBLISH')
        &&count(array_filter($v['events'],static fn($item)=>$item['id']===$id))===($hours===1?0:1),
        "Correct $hours hour window, deduplication and rotation");
}
scope_check(in_array('history_gap',$v['coverage']['issues'],true),'Gaps in historical data remain explicit');
$policy=vp3_specialist_management_state_v1($pdo,$one);
vp3_specialist_management_update_v1($pdo,$one,'research',$policy['revision'],['enabled'=>false]);
$v=$report(168);
scope_check(!$v['roles']['research']['eligible']&&!in_array($id,array_column($v['events'],'id'),true)
    &&$v['stamp']!==$first['stamp'],'Revoking a contributing role hides historical joint results immediately');
try{vp3_prod_unpack_v1('z.invalid');throw new LogicException('Accepted invalid history');}
catch(RuntimeException $ok){scope_check(true,'Invalid compressed history fails closed');}
