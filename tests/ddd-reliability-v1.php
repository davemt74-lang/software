<?php
declare(strict_types=1);
// No host database or real clock waits. Exercise production DDD reducers in a
// private owner fixture and verify metadata redaction across the whole roster.
if(PHP_SAPI!=='cli'||defined('STONEFELLOW_ROOT')||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
[$live,$policy,$scope,$access,$settings]=vp3_ddd_test_scope_v10($pdo,$one,17,170);
$expected=vp3_ddd_expected_v13($pdo,$live,$policy,time());
$n=0;
$verify=static function(bool $valid,string $reason)use(&$n):void{
    if(!$valid)throw new RuntimeException($reason);
    ++$n;
};
$verify(count($expected)===29,'Wrong roster');
$verify(vp3_ddd_database_v10($pdo)===['engine'=>'SQLite','isolation'=>'unknown'],'SQLite observer');
$window=[];$t=1710000000;
foreach(['open','closed'] as $mode){
    vp3_ddd_begin_v10($window,$scope,$access,$settings,$mode,45,$t,900);
    $r=&$window['active'];$r['expected']=$expected;
    $emit=static function(int $at,string $event,array $detail=[])use(&$window,$scope):void{
        vp3_ddd_tick_v10($window,$at,$event,170,17,$scope[3],200,'initiative.plan',$detail);
    };
    if($mode==='closed')$emit($t+1,'depart');
    $start=$r['start'];$end=$r['end'];
    if($mode==='open')for($at=$start;$at<=$start+300;$at+=60)$emit($at,'beat');
    $i=0;
    foreach(array_keys($expected) as $role){
        $at=$start+310+$i++;
        $event=['role'=>$role,'pass'=>str_repeat($i%2?'1':'2',16),'job'=>3000+$i,'attempt'=>2,
            'trace'=>str_repeat('d',16),'receipt_ref'=>140000+$i,'cause'=>'background','origin'=>'timer',
            'claimed'=>$at-1,'began'=>$at-0.5,'committed'=>true,'ok'=>true,'diagnostic'=>[
                'job.retry'=>1,'job.rollback'=>1,'db.owner_lock'=>20000,'db.commit'=>300,'job.provider_rejected'=>0,
                'db.owner_hold'=>-1,'db.job_save'=>'PRIVATE_VALUE','PRIVATE_SOURCE'=>33]];
        $emit($at,'jobs',$event);$emit($at,'jobs',$event);
    }
    if($mode==='open')for($at=$start+360;$at<$end;$at+=60)$emit($at,'beat');
    $emit($end,'visit');
    $snapshot=vp3_ddd_public_v10($window,$end,$settings)['active'];
    $e=$snapshot['evidence'];
    $verify($e['attempts']===29&&$e['commits']===29&&count($e['timeline'])===29,$mode.' duplicate job');
    $verify(array_column($e['timeline'],'role')===array_keys($expected),$mode.' missing role evidence');
    foreach($e['timeline'] as $row){
        $verify($row['matched']&&$row['distinct']&&$row['attempt']===2&&$row['facts']['job.retry']===1
            &&$row['facts']['db.commit']===300&&!isset($row['facts']['db.owner_hold'])&&!isset($row['facts']['db.job_save'])
            &&strlen($row['receipt'])===20&&strlen($row['trace'])===20,$mode.' unsafe attempt');
    }
    $verify(!preg_match('/PRIVATE_|dddddddddddddddd|1111111111111111|2222222222222222/',json_encode($snapshot)),'Raw identifiers');
    if($mode==='closed')$verify($e['independent']===29&&$e['repeated'],'Repeated worker passes');
    $window['runs'][$mode]=$r;
    unset($r,$window['active']);$t=$end+60;
}
$verify($window['runs']['open']['id']!==$window['runs']['closed']['id'],'Different windows');
$sample=$window['runs']['closed'];
for($i=0;$i<45;++$i){
    vp3_ddd_attempt_record_v13($sample,$sample['end']-5,['job'=>6000+$i,'attempt'=>1,'role'=>'ob1',
        'pass'=>str_repeat('e',16),'claimed'=>$sample['end']-8,'began'=>$sample['end']-7], 'timer');
}
$summary=vp3_ddd_proof_summary_v13($sample);
$verify(count($summary['timeline'])===32&&$summary['attempts']===74&&$summary['commits']===29,'Bounded detail retains counts');
// A disposable script location activates the actual bounded process log.
// A prior owner's wait, arbitrary labels and raw IDs cannot enter a job trace.
$root=STONEFELLOW_ROOT;
mkdir($root.'/includes',0700,true);
copy(dirname(__DIR__).'/includes/cloud-process-debug-v1.php',$root.'/includes/cloud-process-debug-v1.php');
require $root.'/includes/cloud-process-debug-v1.php';
$_SERVER['SCRIPT_FILENAME']=$root.'/fixture-worker.php';
touch($_SERVER['SCRIPT_FILENAME']);
putenv('VP3_PROCESS_DEBUG=on');
Vp3CloudProcessV1::begin();
Vp3CloudProcessV1::decision('auth','lookup_unavailable');
Vp3CloudProcessV1::decision('auth','PRIVATE_REASON');
Vp3CloudProcessV1::decision('job','provider_rejected');
usleep(1000);
Vp3CloudProcessV1::claim(938474783);
Vp3CloudProcessV1::duration('db.job_claim',hrtime(true)-5000000);
Vp3CloudProcessV1::decision('job','claimed');
$claimed=microtime(true);
Vp3CloudProcessV1::decision('job','deadlock');
Vp3CloudProcessV1::decision('job','retry');
Vp3CloudProcessV1::duration('db.commit',hrtime(true)-1200000);
Vp3CloudProcessV1::decision('job','committed');
$detail=vp3_ddd_attempt_v13(['run_id'=>938474783,'action'=>['attempt_count'=>2]],
    ['ok'=>true,'receipt'=>['receipt_id'=>94378996,'run'=>['status'=>'completed']]],microtime(true),$claimed,'ob1');
$trace=$detail['diagnostic'];
$verify($detail['committed']&&$trace['db.job_claim']>=5000&&$trace['db.commit']>=1200
    &&$trace['job.deadlock']===1&&$trace['job.retry']===1&&$trace['job.committed']===1
    &&!isset($trace['job.provider_rejected'])&&!isset($trace['auth.lookup_unavailable']),'Accurate worker attribution');
usleep(1000);
Vp3CloudProcessV1::claim(923485771);
Vp3CloudProcessV1::decision('job','save_failed');
usleep(1000);
$verify(!Vp3CloudProcessV1::jobEvidence(microtime(true),83746293),'Different owner and run');
Vp3CloudProcessV1::finish();
$recent=Vp3CloudProcessV1::recent();
$verify(count($recent)===1&&$recent[0]['decisions']['auth.lookup_unavailable']===1
    &&!preg_match('/PRIVATE_|938474783|923485771|94378996/',json_encode($recent)),'Bounded private process log');

// The controller still performs CSRF and account checks after early release.
require_once dirname(__DIR__).'/includes/request-performance.php';
if(!is_dir($root.'/api'))mkdir($root.'/api',0700,true);
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['SCRIPT_FILENAME']=$root.'/api/agent-activity-v94.php';
touch($_SERVER['SCRIPT_FILENAME']);
$_POST=['action'=>'heartbeat','reason'=>'pagehide','state'=>'idle','working_attention_binding'=>'opaque','csrf_token'=>'opaque','context'=>'{}'];
$verify(request_performance_snapshot_v1(),'A bounded departure can release its session early');
$_POST['reason']='other';
$verify(!request_performance_snapshot_v1(),'General form POST remains attached');
echo "DDD_RELIABILITY=PASS $n checks, 29 roles per simulated 45-minute mode, retries and redaction\n";
