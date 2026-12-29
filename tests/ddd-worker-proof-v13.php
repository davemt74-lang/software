<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||function_exists('db')||defined('STONEFELLOW_ROOT'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
define('VP3_CLOUD_RUNNER_ACTIVE_V1',true);
[$live,$policy,$scope,$access,$settings]=vp3_ddd_test_scope_v10($pdo,$one,17,170);
vp3_ddd_store_v10(1,static function(&$s)use($scope,$access,$settings){
    vp3_ddd_begin_v10($s,$scope,$access,$settings,'closed',45,time()-305,900);
},true);
vp3_initiative_schedule_v1($pdo,$one,17);
// Normalize nullable scheduling columns from the legacy fixture.
$pdo->exec("UPDATE agent_workflow_runs SET pause_requested_at=NULL,lease_expires_at=NULL,current_action_id=NULL,created_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP,next_attempt_at=NULL WHERE capability_key='initiative.plan'");
$time=microtime(true);
// Stop at the real claim. Simulate a transport failure without dispatching it.
$poll=agent_worker_cloud_poll_v1910($pdo,$one);
scope_check(isset($poll['claim']['run_id'])&&$poll['claimed_at']>=$time&&$poll['claimed_at']<=microtime(true),
    'Lease handoff carries a real wall-clock timestamp');
$evidence=vp3_ddd_attempt_v13($poll['claim'],['ok'=>false],microtime(true),$poll['claimed_at'],'ob1');
vp3_ddd_observe_v10(1,'jobs',170,17,$scope[3],1,'initiative.plan',['ok'=>false,'origin'=>'cloud']+$evidence);
$window=vp3_ddd_store_v10(1,static fn(&$s)=>$s['active']);
$sample=array_values($window['proof']['attempts']??[])[0]??[];
scope_check($sample&&$sample[3]>=floor(1000*$time)&&$sample[3]<=$sample[4]&&$sample[4]<=microtime(true)*1000,
    'Stored wall-clock claim precedes execution');
scope_check($sample[2]==='ob1'&&!$sample[6]&&!vp3_ddd_proof_summary_v13($window)['independent'],
    'Unsuccessful worker evidence cannot supply an independent success');
echo "DDD_WORKER_PROOF_V13=PASS\n";
