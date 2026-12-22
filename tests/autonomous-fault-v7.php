<?php
declare(strict_types=1);

// Faults must never damage the primary trial. Each invocation uses a fresh matched account.
if (PHP_SAPI!=='cli')exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
$started=hrtime(true);
switch($argv[1]??''){
case 'timestamp':
    $pdo->exec("UPDATE agent_memory_items SET metadata_json=json_set(metadata_json,'$.progress.checked_epoch','invalid-date')
        WHERE user_id=1 AND user_agent_id=17 AND subject='specialist-review-v2:research'");
    $seen=[];
    for($i=0;$i<5;++$i){
        $claims=vp3_review_reserve_v2($pdo,$one,$binding);
        $seen+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
    }
    $s=vp3_review_load_v2($pdo,1,17);
    scope_check(array_keys($s['invalid'])===['research']&&!isset($seen['research'])&&count($seen)===27,
        'bad Research time stays quarantined and 27 other readers continue');
    break;
case 'model':
    vp3_initiative_schedule_v1($pdo,$one,17,false);
    $plans=scope_runs(1,17,'initiative.plan');
    $id=(int)end($plans)['id'];$count=0;
    $failed=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$id),static function()use(&$count):string{
        ++$count;
        throw new RuntimeException('Local interrupted model');
    },allowDelivery:false);
    $receipts=vp3_role_rows_v3($pdo,$scope,'assessment',time());
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    $read=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
    scope_check(empty($failed['ok'])&&$count===1&&!$receipts&&!scope_messages()&&count($read)===6,
        'interrupted model gets no successful assessment or delivery and the next readers still run');
    break;
case 'late':
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    $role=array_key_first($claims);$old=[$role=>$claims[$role]];
    unset($claims[$role]);
    $read=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
    for($i=0;$i<4;++$i){
        $claims=vp3_review_reserve_v2($pdo,$one,$binding);
        $read+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
    }
    scope_check(count($read)===27&&!isset($read[$role]),'late reader leaves 27 peers operational');
    sleep(VP3_REVIEW_LEASE_V2+1);
    $successor=vp3_review_reserve_v2($pdo,$one,$binding);
    $expired=vp3_review_discover_v2($pdo,$one,$binding,$old,[]);
    $fresh=vp3_review_discover_v2($pdo,$one,$binding,$successor,[]);
    scope_check(!$expired&&($fresh[$role]??'')==='ready','late reply rejected and successor committed a new inspection');
    break;
case 'grant':
    // Withdraw one role after the source was read but before commit.
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    $role='annotation';
    $snapshot=vp3_coordination_sources_v1($pdo,$one,$binding,specialistOnly:$role);
    $staged=vp3_review_result_v2($role,$snapshot);
    scope_check(isset($claims[$role])&&$staged['found']>0,'live grant has a finding before withdrawal');
    si_edit($role,['enabled'=>false]);
    $late=vp3_review_commit_v2($pdo,$one,$binding,[$role=>$claims[$role]],[$role=>$staged]);
    unset($claims[$role]);
    $read=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
    $other=vp3_role_rows_v3($pdo,vp3_role_scope_v3($two,$secondary),'inspection',time());
    scope_check(!$late&&!$other&&count($read)===5,'withdrawal prevents stale credit without touching unrelated or foreign work');
    break;
default:exit(64);
}
$ms=(hrtime(true)-$started)/1e6;
scope_check($ms<120000,'recovery or safe hold reached inside 120 seconds');
echo 'FAULT7 '.json_encode(['case'=>$argv[1],'ms'=>round($ms,2)]).PHP_EOL;
