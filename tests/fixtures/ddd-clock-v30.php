<?php
declare(strict_types=1);
// Included only by the isolated CLI fixture after creating the test owner.
if(PHP_SAPI!=='cli'||!defined('VP3_TRIAL_RECOVERY_V7')||!isset($pass,$view,$check,$roles,$binding,$pdo))exit(64);
require_once dirname(__DIR__,2).'/includes/ddd-windows-v10.php';
[$live,$policy,$scope,$access,$settings]=vp3_ddd_test_scope_v10($pdo,$one,17,170);
$keepWatchFresh=in_array('--refresh-watch',$argv,true);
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
        return $s['active'];
    },true);
    if(!$visible)vp3_ddd_observe_v10(1,'depart',170,17);
    // Only shorten the smoke fixture after departure has set the start.
    // Retain DDD's supported duration field so the pair matcher can reuse it.
    $r=vp3_ddd_store_v10(1,static function(&$s)use($matched,$prior){
        $a=&$s['active'];
        if($matched===8)$a['end']=$a['start']+480;
        scope_check(!$prior||$prior['pair']===$a['pair'],'Paired with the same open window');
        return $a;
    });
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
        // Separate freshness control. Use only the offline fixture transport.
        if($keepWatchFresh&&($turns||!$visible)&&$turns%4===0){
            $tick=vp3_github_watch_tick_v1($pdo,null,'trial_github_transport_v7');
            scope_check(!$tick['errors'],'Watch reads offline fixture');
            trial_github_list_v7($pdo,$one);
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
    scope_check($end-$start===$matched*60&&(!$prior||$prior['pair']===$sample['pair'])
        &&empty($sample['settings_changed'])&&empty($sample['hidden'])&&empty($sample['signal_gap'])
        &&empty($sample['competing_session'])&&$sample['max_gap']<=120,'Uninterrupted matched interval');
    $prior=$sample;
    $d=$view();$check($d,$visible);
    $rows=[];
    foreach($d['roles'] as $id=>$role){
        $rows[$id]=array_intersect_key($role,array_flip(['cycles','inspections','last_inspection','away_cycles','review_at','sent','received']));
        if($id!=='ob1'){
            $service=$sample['reliability']['rows'][$id];
            $rows[$id]+=array_intersect_key($service,array_flip(['due','checked','state']));
        }
        scope_check($role['review_at']>=$start&&($id==='ob1'||$role['last_inspection']>=$start),'New native evidence for '.$id);
    }
    $handoffs=count($d['exchanges']);
    $done=count(array_filter($d['exchanges'],static fn($x)=>($x['completed']??0)>=$start&&$x['completed']<$end));
    $evidence=array_intersect_key($sample['reliability'],array_flip(['due','served','partial','unconfirmed','unresolved']));
    echo 'SAMPLE='.json_encode(compact('mode','start','end','turns','after','handoffs','done','evidence')+['roles'=>$rows],JSON_THROW_ON_ERROR).PHP_EOL;
    fflush(STDOUT);
}
exit;
