<?php
declare(strict_types=1);

// Real local Initiative policy and storage. No provider calls or external deliveries.
require __DIR__.'/agent-initiative-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-top-of-mind-v1.php';
function isolation_check(bool $ok,string $expectation):void{
    if(!$ok)throw new RuntimeException('FAIL '.$expectation);
    $GLOBALS['isolationChecks']++;
}
$isolationChecks=0;
$clock=time();
$all=[];
foreach(vp3_specialist_catalog_v1() as $id=>$role){
    $all[$id]=array_replace(vp3_specialist_runtime_access_v1($pdo,$user,$id,true),['allowed'=>true,'activity_mode'=>'proactive']);
}
$roster=vp3_specialist_cycle_reduce_v1([],$all,[],$clock-300);
$due=vp3_specialist_cycle_reduce_v1($roster['specialists'],$all,[],$clock);
$checked=static fn(array $s):int=>count(array_filter(array_column($s['specialists'],'checked_epoch')));
isolation_check(count($due['due'])===28&&$checked($due)===0,'becoming due alone cannot verify any of the 28 roles');
// A still-running reader is fenced. Once its lease expires it must not
// fall behind 27 repeat inspections that became eligible in the meantime.
$busy=$due['specialists'];
$lateRole=$due['due'][0];
foreach($busy as $role=>&$reading){
    $reservation=vp3_review_claim_v2($reading,$clock);
    if($role===$lateRole){$lateToken=$reservation;continue;}
    $reading['workload']=['running'=>5];
    $observation=vp3_review_result_v2($role,['coverage'=>[$role=>'ready'],'items'=>[]]);
    isolation_check(vp3_review_finish_v2($reading,$reservation,$observation,$clock+1),"$role completed while another role stalled");
}
unset($reading);
$until=$clock+VP3_REVIEW_LEASE_V2;
$beforeExpiry=vp3_specialist_cycle_reduce_v1($busy,$all,[],$until-1);
$afterExpiry=vp3_specialist_cycle_reduce_v1($busy,$all,[],$until);
isolation_check(count($beforeExpiry['due'])===27&&!in_array($lateRole,$beforeExpiry['due'],true)
    &&$afterExpiry['due'][0]===$lateRole,'the first recovery batch reclaims expired work ahead of repeat checks, never a live claim');
$recovery=$afterExpiry['specialists'][$lateRole];
$newToken=vp3_review_claim_v2($recovery,$until);
$recheck=vp3_review_result_v2($lateRole,['coverage'=>[$lateRole=>'ready'],'items'=>[]]);
isolation_check($newToken!==null&&!vp3_review_finish_v2($recovery,$lateToken,$recheck,$until+1)
    &&vp3_review_finish_v2($recovery,$newToken,$recheck,$until+1),'only the replacement reader can complete the recovered inspection');
$oldLimit=getenv('VP3_INITIATIVE_MAX_JOBS');
foreach([['1',1],['3',3],['8',8],['bogus',3],['99',8]] as [$setting,$expected]){
    putenv('VP3_INITIATIVE_MAX_JOBS='.$setting);
    $fresh=vp3_specialist_cycle_reduce_v1($roster['specialists'],$all,[],$clock);
    isolation_check(vp3_initiative_limits_v1()['max_jobs']===$expected&&count($fresh['due'])===28,
        'job setting '.$setting.' leaves all discovery deadlines intact');
}
putenv($oldLimit===false?'VP3_INITIATIVE_MAX_JOBS':'VP3_INITIATIVE_MAX_JOBS='.$oldLimit);
foreach([0,1,3,8] as $slots){
    $admissions=array_fill_keys(array_slice($due['due'],0,$slots),true);
    foreach([0,3,28] as $proved){
        $state=$due;
        foreach($due['due'] as $i=>$id){
            $row=&$state['specialists'][$id];
            $token=vp3_review_claim_v2($row,$clock);
            isolation_check($token!==null&&vp3_review_claim_v2($row,$clock)===null,"exclusive claim for $id");
            if($i<$proved){
                $result=vp3_review_result_v2($id,['coverage'=>[$id=>'ready'],'items'=>[]]);
                isolation_check(vp3_review_finish_v2($row,$token,$result,$clock+1),"verified source for $id");
                isolation_check(!vp3_review_finish_v2($row,$token,$result,$clock+2),"no replay for $id");
            }
            $row['assessment_run_id']=133;
            vp3_review_assignment_v2($row,133,isset($admissions[$id]));
            unset($row);
        }
        if($slots===3){
            // Round-trip the comparison through the native store with synthetic evidence.
            // No user setting is changed. These fixtures are discarded after each comparison.
            $state['next_review_epoch']=vp3_review_next_v2($state['specialists'],$clock+1);
            $loaded=vp3_initiative_in_scope_v1($user,0,static function()use($pdo,$user,$state){
                $pdo->beginTransaction();
                try{
                    vp3_initiative_owner_lock_v1($pdo,$user);
                    vp3_specialist_cycle_write_v1($pdo,$user,0,$state);
                    return vp3_specialist_cycle_read_v1($pdo,1,0);
                }finally{$pdo->rollBack();}
            });
            $remaining=count(array_filter($loaded['specialists'],static fn($r)=>$r['next_review_epoch']<=$clock));
            isolation_check(count($loaded['specialists'])===28&&$checked($loaded)===$proved&&$remaining===28-$proved,
                'reloading preserves the exact verified and unresolved totals');
            echo "Saved comparison • assignments 3 • verified $proved • unresolved $remaining\n";
        }
        isolation_check($checked($state)===$proved,"$slots assignments and $proved real inspections");
        isolation_check(count(array_filter($state['specialists'],fn($row)=>$row['assignment']==='admitted'))===$slots,'admissions counted separately');
    }
}
foreach($all as $id=>$permission){
    $backlog=vp3_specialist_cycle_reduce_v1($roster['specialists'],[$id=>$permission],[$id=>['pending'=>true,'last_work_epoch'=>$clock-1]],$clock);
    isolation_check($backlog['due']===[$id]&&$backlog['specialists'][$id]['next_review_epoch']===$clock,"$id is still due with pending work");
    $row=$backlog['specialists'][$id];
    foreach([-1,0,1] as $offset){
        $probe=$row;
        $lease=vp3_review_claim_v2($probe,$clock+$offset);
        isolation_check(($offset<0)===($lease===null),"$id boundary");
    }
    $old=vp3_review_claim_v2($row,$clock);
    $new=vp3_review_claim_v2($row,$clock+120);
    isolation_check($row['attempt_due_epoch']===$clock&&$row['attempt_gap_seconds']===120
        &&$row['eligible_delay_seconds']===30,"$id separates old deadline from expired lease and service delay");
    $empty=vp3_review_result_v2($id,['coverage'=>[$id=>'ready'],'items'=>[]]);
    isolation_check($new!==null&&$old!==$new&&!vp3_review_finish_v2($row,$old,$empty,$clock+121),"expired claimant rejected for $id");
    $partial=vp3_review_result_v2($id,['coverage'=>[$id=>'limited'],'items'=>[]]);
    isolation_check(vp3_review_finish_v2($row,$new,$partial,$clock+121)&&$row['checked_epoch']===0
        &&$row['next_review_epoch']===$clock&&$row['retry_epoch']>$clock+121,"$id partial check retains its original deadline");
    $probe=$row;
    isolation_check(!vp3_review_claim_v2($probe,$row['retry_epoch']-1)
        &&vp3_review_claim_v2($probe,$row['retry_epoch'])!==null
        &&$probe['attempt_due_epoch']===$clock&&$probe['eligible_delay_seconds']===0,"$id resumes at its retry deadline");
    foreach(['on_request_only','user_disabled'] as $reason){
        $revoked=vp3_specialist_cycle_reduce_v1([$id=>$row],[$id=>array_replace($permission,['allowed'=>false,'reason'=>$reason])],[],$clock+800);
        isolation_check(!$revoked['due']&&vp3_review_claim_v2($revoked['specialists'][$id],$clock+800)===null,"$id respects $reason");
    }
}
foreach($all as $id=>$grant){
    $base=vp3_review_initial_v2(vp3_specialist_runtime_stamp_v1($grant),$clock-300);
    $sample=vp3_review_result_v2($id,['coverage'=>[$id=>'ready'],'items'=>[]]);
    foreach([[0,0,300],[1,0,120],[2,0,60],[5,0,30],[0,1,30]] as [$running,$expired,$seconds]){
        $probe=$base;
        $probe['workload']=['running'=>$running,'expired'=>$expired];
        $token=vp3_review_claim_v2($probe,$clock);
        isolation_check(vp3_review_finish_v2($probe,$token,$sample,$clock+1)
            &&$probe['next_review_epoch']===$clock+1+$seconds
            &&vp3_review_explanation_v1($probe)['interval']===$seconds,"$id scales its own review deadline with workload");
    }
    $probe=$base;
    $sample['found']=7;
    $token=vp3_review_claim_v2($probe,$clock);
    isolation_check(vp3_review_finish_v2($probe,$token,$sample,$clock+1)
        &&$probe['reflection']['changed']&&$probe['next_review_epoch']===$clock+31,"$id brings new findings forward");
    $token=vp3_review_claim_v2($probe,$clock+31);
    isolation_check(vp3_review_finish_v2($probe,$token,$sample,$clock+32)
        &&!$probe['reflection']['changed']&&$probe['next_review_epoch']===$clock+332,"$id unchanged inputs settle back to routine checks");
}
isolation_check(vp3_review_result_v2('research',['coverage'=>['tasks'=>'ready'],'items'=>[]])['coverage']==='unavailable','one specialist cannot complete a sibling');
$ref='office:task:12';
$record=['specialist'=>'planning','ref'=>$ref,'revision'=>str_repeat('a',64)];
$wrong=['coverage'=>['planning'=>'ready'],'items'=>[$ref=>$record]];
isolation_check(vp3_review_result_v2('planning',$wrong)['coverage']==='unavailable','a relabeled Tasks record cannot verify Planning');
$record['specialist']='tasks';
$right=['coverage'=>['tasks'=>'ready'],'items'=>[$ref=>$record]];
isolation_check(vp3_review_result_v2('tasks',$right)['found']===1,'a current record verifies only its native role');
isolation_check(vp3_review_observations_v2(['coverage'=>['tasks'=>'ready']])===[],'missing result set cannot mean verified empty');
echo "SPECIALIST_ISOLATION_V2=PASS ($isolationChecks cases)\n";
// Leave a real OB1 claim executing. Trigger the server scheduler with no Chat event.
vp3_initiative_chat_v1($pdo,$user,vp3_agent_chat_principal_v380($user,null),['conversation_id'=>42],'on',null);
$policy=vp3_initiative_policy_v1($user,0);
$pdo->exec("DELETE FROM agent_workflow_events;DELETE FROM agent_workflow_receipts;DELETE FROM agent_workflow_actions;
    DELETE FROM agent_workflow_runs;DELETE FROM agent_memory_items WHERE memory_type='initiative_sweep'");
$start=static function(array $actor,array $policy,int $now)use($pdo):array{
    return vp3_initiative_in_scope_v1($actor,0,static function()use($pdo,$actor,$policy,$now):array{
        $pdo->beginTransaction();
        vp3_initiative_owner_lock_v1($pdo,$actor);
        $r=vp3_specialist_cycle_tick_v1($pdo,$actor,$policy,$now);
        $pdo->commit();
        return $r;
    });
};
$initial=$start($user,$policy,$clock-301);
$goal=['binding'=>$policy,'sources'=>['calendar:event:42'=>str_repeat('a',64)]];
isolation_check(vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$goal,hash('sha256','independent turns'),$runId),'OB1 fixture admitted');
$duplicateRun=null;
isolation_check(!vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$goal,hash('sha256','independent turns'),$duplicateRun)
    &&$duplicateRun===null&&$checked(vp3_specialist_cycle_read_v1($pdo,1,0))===0,'duplicate admission changes neither receipts nor inspection counts');
$active=agent_job_claim_run_v1900($pdo,$user,$runId,'cloud',agent_worker_cloud_worker_id_v1910(1),180);
isolation_check(!empty($active)&&vp3_ob1_assessment_pending_v1($pdo,$user,$policy,true),'OB1 has an actual outstanding claim');
$pdo->exec("UPDATE agent_memory_items SET metadata_json='{}' WHERE subject='specialist-review-v2:research' AND user_id=1");
$before=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
$browser=vp3_initiative_schedule_v1($pdo,$user,0,false);
isolation_check($browser['attempted']===0&&$browser['verified']===0,'Open Chat cannot certify server review coverage');
$service=vp3_initiative_schedule_v1($pdo,$user,0);
isolation_check($service['attempted']>VP3_REVIEW_BATCH_V2&&!$service['failed'],'A single worker turn goes beyond the first reservation');
$state=vp3_specialist_cycle_read_v1($pdo,1,0);
isolation_check(array_keys($state['invalid'])===['research']&&count($state['specialists'])===27,'damaged Research does not poison the roster');
$attempts=0;$proofs=0;$queued=0;
foreach($state['specialists'] as $id=>$row){
    if(in_array($row['outcome'],['paused','on_request'],true)){
        isolation_check(!$row['attempt_epoch']&&!$row['checked_epoch'],"$id was not woken");continue;
    }
    isolation_check($row['attempt_epoch']>0&&!isset($row['lease']),"$id had a fair turn while OB1 was busy");
    $attempts++;
    if($row['handoff'])$queued++;
    if($row['coverage']==='ready'){
        isolation_check($row['checked_epoch']>0&&strlen($row['evidence'])===64,"$id inspection has bounded server evidence");
        $proofs++;
    }else isolation_check(!$row['checked_epoch']&&$row['next_review_epoch']<=$clock&&$row['retry_epoch']>$clock,"$id incomplete coverage visibly outstanding");
}
isolation_check($service['attempted']===$attempts&&$service['verified']===$proofs,'Service counters reflect actual committed coverage');
isolation_check($proofs>0&&$queued>0&&$attempts>VP3_REVIEW_BATCH_V2,'at least one native inspection, deferred handoff and fair rotation');
isolation_check(vp3_ob1_assessment_pending_v1($pdo,$user,$policy,true),'discovery preserves the busy OB1 claim');
isolation_check((int)$pdo->query("SELECT COUNT(*) FROM agent_workflow_runs WHERE capability_key='initiative.plan' AND status='executing'")->fetchColumn()===1,'no second executive');
isolation_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$before,'discovery alone did not speak');
$other=['id'=>2,'is_active'=>1];
vp3_initiative_chat_v1($pdo,$other,vp3_agent_chat_principal_v380($other,null),['conversation_id'=>43],'on',null);
$binding2=vp3_initiative_policy_v1($other,0);
$start($other,$binding2,$clock-301);
vp3_initiative_schedule_v1($pdo,$other,0);
$isolate=vp3_specialist_cycle_read_v1($pdo,2,0);
isolation_check(empty($isolate['invalid'])&&max(array_column($isolate['specialists'],'attempt_epoch'))>= $clock,'a second owner proceeds');
isolation_check(vp3_specialist_cycle_read_v1($pdo,1,7)===[],'distinct Agent cannot borrow evidence');
$pdo->exec('PRAGMA query_only=ON');
$view=array_column(vp3_specialist_cycle_present_v1($pdo,$user,0,42,$policy,[],[],time(),true),null,'id');
$diagnostic=vp3_review_diagnostics_v2($pdo,$user,$policy,time());
isolation_check($diagnostic['invalid']===1&&$diagnostic['overdue']===$attempts-$proofs
    &&$diagnostic['awaiting_ob1']===$queued,'diagnostic distinguishes overdue, damaged and ready for OB1');
isolation_check(!preg_match('/lease|evidence|PRIVATE|stamp|source_key|revision/',json_encode($diagnostic)),
    'diagnostic contains no authority, source or lease data');
$pdo->exec('PRAGMA query_only=OFF');
isolation_check($view['research']['work_cycle']['coverage']==='invalid'&&$view['planning']['work_cycle']['coverage']!=='invalid','status reader confines the failure');
$coverage=[];
foreach($diagnostic['roles'] as $id=>$review)$coverage[$id]=$review['coverage'];
echo 'Role coverage '.json_encode($coverage,JSON_THROW_ON_ERROR).PHP_EOL;
echo "Native worker • eligible $attempts • source proof $proofs • handoffs $queued\n";
echo "SPECIALIST_ISOLATION_WORKER_V2=PASS ($isolationChecks cases including comparisons)\n";
