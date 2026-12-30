<?php
declare(strict_types=1);
// Included only by the isolated CLI fixture after creating the test owner.
if(PHP_SAPI!=='cli'||!defined('VP3_TRIAL_RECOVERY_V7')||!isset($pass,$view,$check,$roles,$binding,$pdo))exit(64);
require_once dirname(__DIR__,2).'/includes/ddd-windows-v10.php';
[$live,$policy,$scope,$access,$settings]=vp3_ddd_test_scope_v10($pdo,$one,17,170);
$prior=null;
foreach(['open','closed'] as $mode){
    $visible=$mode==='open';
    if(!$visible){
        echo "CLOSE\n";fflush(STDOUT);
        if(trim((string)fgets(STDIN))!=='closed')throw new RuntimeException('No browser exit proof.');
        $pdo->exec('DELETE FROM agent_activity_state');
    }
    $armed=time();
    $expected=vp3_ddd_expected_v13($pdo,$live,$policy,$armed+($visible?1:90));
    $r=vp3_ddd_store_v10(1,static function(&$s)use($scope,$access,$settings,$mode,$matched,$armed,$expected){
        vp3_ddd_begin_v10($s,$scope,$access,$settings,$mode,$matched===45?45:30,$armed,60);
        $s['active']['expected']=$expected;
        if($matched===8)$s['active']['end']=$s['active']['start']+480;
        return $s['active'];
    },true);
    if(!$visible)vp3_ddd_observe_v10(1,'depart',170,17);
    $r=vp3_ddd_store_v10(1,static fn(&$s)=>$s['active']);
    $start=$r['start'];$end=$r['end'];$turns=$after=0;
    echo "WINDOW $mode ".gmdate('c',$start).' through '.gmdate('c',$end)."\n";fflush(STDOUT);
    for($at=$start;$at<$end;$at+=30){
        while(time()<$at)sleep($at-time());
        if(time()>=$end)break;
        if($visible){
            echo "VISIBLE?\n";fflush(STDOUT);
            if(trim((string)fgets(STDIN))!=='visible')throw new RuntimeException('Chat not focused.');
            $pdo->exec('UPDATE agent_activity_state SET last_heartbeat_at=NOW()');
            vp3_ddd_observe_v10(1,'beat',170,17);
        }
        $t=time();
        $result=$pass();
        scope_check($result['state']==='complete'&&$result['roles']===29,'Independent native pass');
        ++$turns;
        if($t>$start+210&&time()<$end)++$after;
        if($turns%10===0){echo "WINDOW $mode $turns passes, $after after cutoff\n";fflush(STDOUT);}
    }
    if(time()<$end)sleep($end-time());
    $sample=vp3_ddd_store_v10(1,static function(&$s)use($mode,$end,$settings){
        vp3_ddd_tick_v10($s,$end);
        $s['runs'][$mode]=$s['active'];unset($s['active']);
        return vp3_ddd_public_v10($s,$end,$settings)['runs']->$mode;
    });
    scope_check($sample['outcome']==='complete'&&empty($sample['proof_gap'])&&$after>=2,'Valid clock window');
    $d=$view();$check($d,$visible);
    $rows=[];
    foreach($d['roles'] as $id=>$role){
        $rows[$id]=array_intersect_key($role,array_flip(['cycles','inspections','last_inspection','away_cycles','review_at','sent','received']));
        scope_check($role['review_at']>=$start&&($id==='ob1'||$role['last_inspection']>=$start),'New native evidence for '.$id);
    }
    $handoffs=count($d['exchanges']);
    $done=count(array_filter($d['exchanges'],static fn($x)=>($x['completed']??0)>=$start&&$x['completed']<$end));
    $evidence=array_intersect_key($sample['reliability'],array_flip(['due','served','partial','unconfirmed','unresolved']));
    echo 'SAMPLE='.json_encode(compact('mode','start','end','turns','after','handoffs','done','evidence')+['roles'=>$rows],JSON_THROW_ON_ERROR).PHP_EOL;
    fflush(STDOUT);
}
exit;
