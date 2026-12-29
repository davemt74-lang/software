<?php
declare(strict_types=1);
// Exercise actual DDD reducers and the live read-only roster on a synthetic
// database. Time here is controlled. Real browser exit is covered separately.
if(PHP_SAPI!=='cli'||defined('STONEFELLOW_ROOT')||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
[$live,$policy,$scope,$access,$settings]=vp3_ddd_test_scope_v10($pdo,$one,17,170);
$all=vp3_ddd_expected_v13($pdo,$live,$policy,time());
if(count($all)!==29)throw new LogicException('Wrong roster');
$checks=$total=0;
$assert=static function($condition,string $message)use(&$checks){
    ++$checks;
    if(!$condition)throw new LogicException($message);
};
$base=1700000000;
$tab=str_repeat('a',32);
foreach(['open','closed'] as $mode){
    $closed=$mode==='closed';
    $s=[];
    vp3_ddd_begin_v10($s,$scope,$access,$settings,$mode,45,$base,900);
    $r=&$s['active'];
    $expected=['ob1'=>['state'=>'coordinator']];
    foreach(array_keys(vp3_specialist_catalog_v1()) as $role)$expected[$role]=['state'=>'scheduled','next'=>$base+6000];
    $r['expected']=$expected;
    $send=static function(&$state,int $at,string $event,array $detail=[])use($scope){
        vp3_ddd_tick_v10($state,$at,$event,$scope[2],$scope[1],$scope[3],0,'initiative.plan',$detail);
    };
    if($closed){
        $send($s,$base+3,'depart',['tab'=>$tab,'seq'=>1]);
        $assert($r['start']===$base+93&&$r['end']===$base+2793,'Departure resets both endpoints');
    }else $send($s,$base+1,'beat',['tab'=>$tab,'seq'=>1]);
    $start=$r['start'];$end=$r['end'];
    $p=$start+21;
    $roles=0;
    foreach(array_keys($all) as $role){
        $isOb1=$role==='ob1';
        $obligation=['to'=>'ob1','at'=>$p,'completed'=>$p+1,'outcome'=>'changed'];
        $packet=['cycle'=>1,'origin'=>'timer','observations'=>$isOb1?[]:[$role=>['same',0]],
            'rows'=>[$role=>['next_review_epoch'=>$p+1000]],
            'exchanges'=>$isOb1?['PRIVATE_CASE'=>$obligation]:[]];
        $x=unserialize(serialize($s));$blocked=unserialize(serialize($s));
        $send($x,$p,'expect',['access'=>$access,'targets'=>$isOb1?[]:[$role=>[]]]);
        $send($x,$p+1,'loops',$packet);
        $v=vp3_ddd_public_v10($x,$p+2,$settings)['active'];
        $l=$v['leadership'];
        $assert($isOb1?($l['coordinator']===1&&!$l['coordinator_pending']):
            ($l['full']===1&&$l['roles'][$role]['checked']===1),"$role $mode allowed");
        $send($blocked,$p,'expect',['access'=>'wrong','targets'=>[$role=>[]]]);
        $no=vp3_ddd_public_v10($blocked,$p+1,$settings)['active'];
        $assert($no['settings_changed']&&!$no['leadership']['served']&&!$no['leadership']['coordinator'],"$role $mode revoked");
        $send($x,$p+1,'loops',$packet);
        $again=vp3_ddd_public_v10($x,$p+2,$settings)['active'];
        $assert($v===$again&&!str_contains(json_encode($again),'PRIVATE_CASE'),"$role $mode replay");
        ++$roles;$total+=3;
    }
    $r['expected']['planning']['next']=$start+23*60;
    $early=$start+210;
    $job=static fn($id,$at,$pass)=>['role'=>'ob1','origin'=>'cron','job'=>$id,'attempt'=>1,'pass'=>str_repeat($pass,16),
        'claimed'=>$at,'began'=>$at,'ok'=>true,'committed'=>true,'cause'=>'requested','created'=>$base-200];
    $seq=1;
    $pulse=static function($from,$to)use(&$s,$send,$tab,&$seq,$closed){
        if(!$closed)for($t=$from;$t<$to;$t+=60)$send($s,$t,'beat',['tab'=>$tab,'seq'=>++$seq]);
    };
    $pulse($start+60,$early);
    $send($s,$early+1,'jobs',$job(1,$early,'a'));
    $send($s,$early+2,'jobs',$job(2,$early+1,'b'));
    $send($s,$early+3,'jobs',$job(3,$early+2,'c'));
    $send($s,$early+4,'jobs',$job(3,$early+2,'c'));
    $send($s,$early+5,'loops',['origin'=>'timer','cycle'=>1,'exchanges'=>['SECRET_HANDOFF'=>['at'=>$early,'to'=>'ob1','completed'=>0]]]);
    $pulse($early+30,$start+1400);
    $pending=vp3_ddd_public_v10($s,$start+1400,$settings)['active']['leadership'];
    $assert($pending['waiting']['planning']===20&&$pending['full']===0&&$pending['coordinator_pending']===1,'New duty and OB1 missed despite repeated visits');
    $assert($pending['matched_commits']===2&&$pending['matched_passes']===2&&$pending['window_seconds']===2490
        &&$pending['new_jobs']===0&&$pending['early']===1,'Inherited requests and exact cutoff');
    $x=unserialize(serialize($s));
    $send($x,$start+1405,'loops',['origin'=>'timer','cycle'=>2,'observations'=>['planning'=>['changed',25]],
        'rows'=>['planning'=>['next_review_epoch'=>$start+1420]],
        'exchanges'=>['SECRET_HANDOFF'=>['to'=>'ob1','at'=>$early,'completed'=>$start+1405,'outcome'=>'changed']]]);
    $fixed=vp3_ddd_public_v10($x,$start+1410,$settings)['active']['leadership'];
    $assert($fixed['full']===1&&!$fixed['coordinator_pending'],'Only committed matching service closes both obligations');
    $later=vp3_ddd_public_v10($x,$start+1430,$settings)['active']['leadership'];
    $assert($later['events']===2&&$later['served']===1&&!$later['full'],'Old service cannot hide later obligations');
    for($j=4;$j<=97;$j++)$send($s,$start+1411,'jobs',$job($j,$start+1409,'c'));
    $assert(count($r['proof']['attempts'])===97&&empty($r['proof_gap']),'97th distinct attempt');
    $x=unserialize(serialize($s));$send($x,$start+1412,'grant_change');$send($x,$start+1413,'grant_change');
    $assert($x['active']['grant_changes']===2&&$x['active']['settings_changed'],'Restoring grant does not restore clean comparison');
    $x=unserialize(serialize($s));$send($x,$start+1412,'beat',['tab'=>str_repeat('b',32),'seq'=>1]);
    $assert(!empty($x['active']['competing_session']),'Second device');
    if(!$closed){
        $x=unserialize(serialize($s));
        $send($x,$start+1412,'beat',['tab'=>$tab,'seq'=>$seq+1]);
        $send($x,$start+1412,'hidden',['tab'=>$tab,'seq'=>$seq+2]);
        $assert($x['active']['hidden']===1,'Same-second hidden');
        $send($x,$start+1414,'beat',['tab'=>$tab,'seq'=>$seq+5]);
        $assert($x['active']['signal_gap'],'Missing sequence');
    }
    $pulse($start+1430,$end);
    $send($s,$end,'jobs',$job(98,$end-1,'d'));
    $v=vp3_ddd_public_v10($s,$end+400,$settings)['active'];
    $assert($v['outcome']==='complete'&&$v['evidence']['attempts']===97&&$v['leadership']['matched_passes']===2,'End is exclusive');
    $assert(!preg_match('/SECRET_|PRIVATE_|'.str_repeat('a',32).'|prior_holds|document|obligations/',json_encode($v)),'Private keys stay private');
    $a=vp3_ddd_reference_v14(['a'=>['eligible'=>true,'deadline'=>2],'b'=>['eligible'=>true,'deadline'=>3],
        'c'=>['eligible'=>true,'deadline'=>4],'d'=>['eligible'=>false]],['a'=>1,'b'=>4,'false_lead'=>3]);
    $assert($a===['eligible'=>3,'on_time'=>1,'late'=>1,'missed'=>1,'excluded'=>1,'unsupported'=>1,'unknown'=>0,'recall'=>1/3]
        &&vp3_ddd_reference_v14([],[])['recall']===null,'Recognition recall and unknown denominators');
    echo "$mode $roles roles × 3 DDD controls · 2 matched passes, inherited work and missed coordinator visible\n";
    unset($r);
}
echo "DDD_LEADERSHIP_V14=PASS $total controls, $checks assertions\n";
