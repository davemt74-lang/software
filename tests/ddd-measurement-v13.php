<?php
declare(strict_types=1);
// Exercise real DDD state transitions against deterministic UTC timestamps.
// Never claim that a virtual interval establishes wall-clock host cadence.
if(PHP_SAPI!=='cli'||function_exists('db')||defined('STONEFELLOW_ROOT'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
[$live,$policy,$scope,$access,$settings]=vp3_ddd_test_scope_v10($pdo,$one,17,170);
$expected=vp3_ddd_expected_v13($pdo,$live,$policy,time());
$n=0;
$check=static function($ok,$msg)use(&$n){if(!$ok)throw new RuntimeException($msg);++$n;};
$check(count($expected)===29,'due roster is independent of later worker attempts');
$large=json_encode(['github_source_commit'=>str_repeat('a',40),'commit'=>str_repeat('b',40),'sections'=>str_repeat('x',16384)]);
$check(vp3_ddd_release_id_v13($large)===str_repeat('a',12)&&vp3_ddd_release_id_v13(substr($large,0,8192))===null
    &&vp3_ddd_release_id_v13($large.str_repeat(' ',262144))===null,'Full release metadata, exact source ID and invalidation');
$state=[];$t=1720000000;
foreach(['open','closed'] as $mode){
    vp3_ddd_begin_v10($state,$scope,$access,$settings,$mode,45,$t,900);
    $r=&$state['active'];$r['expected']=$expected;
    $closed=$mode==='closed';$end=$r['end'];
    $check($r['start']===$t+($closed?90:1)&&$end-$r['start']===2700,'exact measurement interval');
    $emit=static function($time,$event='beat',$d=[])use(&$state,$scope){
        vp3_ddd_tick_v10($state,$time,$event,170,17,$scope[3],100,'initiative.prepare',$d);
    };
    $event=static function($at,$job,$pass,$ok=true,$committed=true){
        return ['origin'=>'timer','role'=>'planning','job'=>$job,'attempt'=>1,'pass'=>str_repeat($pass,16),
            'ok'=>$ok,'committed'=>$committed,'claimed'=>$at,'began'=>$at];
    };
    if(!$closed)foreach([120,240,270] as $d)$emit($t+$d);
    $emit($t+300,'jobs',$event($t+300,1,'a'));
    $check(vp3_ddd_proof_summary_v13($r)['passes']===($closed?0:1),'strict wake boundary');
    $emit($t+301,'jobs',$event($t+301,2,'b',false,false));
    $emit($t+302,'jobs',$event($t+301,3,'b',true,false));
    $check(vp3_ddd_proof_summary_v13($r)['passes']===($closed?0:1),'failed and uncommitted excluded');
    $emit($t+302,'jobs',$event($t+301,4,'a'));
    $emit($t+302,'jobs',$event($t+301,4,'a'));
    $emit($t+303,'jobs',$event($t+302,5,'a'));
    $check($r['jobs']===5&&!vp3_ddd_proof_summary_v13($r)['repeated'],'two jobs same pass and duplicate event');
    $emit($t+304,'jobs',$event($t+303,6,'b'));
    $check(vp3_ddd_proof_summary_v13($r)['passes']===2,'distinct passes');
    $emit($t+305,'loops',['origin'=>'timer','observations'=>['planning'=>['changed',180]]]);
    if(!$closed)for($at=$t+330;$at<$end;$at+=60)$emit($at);
    $emit($end,'beat');
    $check($r['outcome']==='complete','exclusive end');
    $r['metrics']=['totals'=>['completed'=>4],'partial'=>false];
    $state['runs'][$mode]=$r;
    unset($r,$state['active']);$t=$end+45;
}
$report=static fn($s)=>vp3_ddd_public_v10($s,$t,$settings);
$pair=$report($state);
$check($pair['current_pair']&&$pair['execution_comparable']&&$pair['repeated_independent'],'comparable independent pair');
$check(count($pair['runs']->closed['evidence']['roles'])===29&&!str_contains(json_encode($pair),'aaaaaaaaaaaaaaaa'),'no raw attempt identifiers');
foreach(['gap','change','hidden','partial','cancelled','active','version','pair'] as $case){
    $bad=$state;
    switch($case){
    case 'gap':$bad['runs']['closed']['proof_gap']=true;break;
    case 'change':$bad['invalidated']['closed']=true;break;
    case 'hidden':$bad['runs']['open']['hidden']++;break;
    case 'partial':$bad['runs']['open']['metrics']['partial']=true;break;
    case 'cancelled':$bad['last_issue']='cancelled';break;
    case 'active':vp3_ddd_begin_v10($bad,$scope,$access,$settings,'open',45,$t);break;
    case 'version':$bad['runs']['open']['build']='bad';break;
    case 'pair':$bad['runs']['closed']['pair']='different';break;
    }
    $check(!$report($bad)['current_pair']&&!$report($bad)['repeated_independent'],$case.' cannot certify success');
}
foreach([120,121] as $gap){
    $x=[];vp3_ddd_begin_v10($x,$scope,$access,$settings,'open',45,$t);
    vp3_ddd_tick_v10($x,$t+$gap,'beat',170,17,$scope[3]);
    $check(($x['active']['outcome']==='running')===($gap===120),'open heartbeat boundary');
}
$x=[];vp3_ddd_begin_v10($x,$scope,$access,$settings,'closed',45,$t);
vp3_ddd_tick_v10($x,$t+90,'visit',170,17,$scope[3]);
$check($x['active']['outcome']==='interrupted','visit at closed start');
echo "DDD_MEASUREMENT_V13=PASS · $n checks · 45 min each simulated · 29 roles\n";
