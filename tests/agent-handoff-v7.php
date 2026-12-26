<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require __DIR__.'/fixtures/inspection-inbox-v7.php';
inspection_inbox_cases_v7($pdo,$pdo,'scope_check');

// Hold a real planner lease while every independent reader commits. Then add retries
// before selection and another full round after selection, during model execution.
vp3_initiative_schedule_v1($pdo,$one,17,false);
$plans=scope_runs(1,17,'initiative.plan');
$active=scope_claim($one,(int)end($plans)['id']);
$native=[];
for($i=0;$i<5;$i++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    $native+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
$first=vp3_role_rows_v3($pdo,$scope,'inspection',time());
scope_check(count($native)===28&&count($first)===28&&vp3_ob1_assessment_pending_v1($pdo,$one,$binding,true),
    'all 28 native inspections finish while OB1 holds another assignment');
$repeat=static function(int $attempt)use($pdo,$scope,$first){
    $pdo->beginTransaction();
    foreach($first as $entry){
        $id=$entry['role_id'];
        $hash=$id==='commerce'?hash('sha256',"page/$attempt"):$entry['evidence'];
        vp3_role_inspection_v3($pdo,$scope,$id,['epoch'=>$entry['authority'],'token'=>"retry/$id/$attempt"],
            ['coverage'=>$entry['status'],'found'=>(int)$entry['item_count'],'evidence'=>$hash],time(),time());
    }
    $pdo->commit();
};
$details=vp3_review_diagnostics_v2($pdo,$one,$binding,time())['roles'];
scope_check($details['github']['coverage_detail']['watch']==='awaiting_first_observation'
    &&$details['profile']['coverage_detail']['catalog']==='unavailable'
    &&$details['marketing']['coverage_detail']['catalog']==='unconfigured'
    &&$details['brainstorm']['coverage_detail']['inputs']==='unavailable'
    &&$details['commerce']['coverage_detail']['pages']==='scanning'
    &&!vp3_review_detail_v7(['inputs'=>'PRIVATE','source'=>'PRIVATE','catalog'=>'PRIVATE']),
    'distinguish source gaps from page progress without exporting provider content');
require_once dirname(__DIR__).'/includes/agent-owner-experience-v6.php';
$view=vp3_owner_roles_v6($pdo,$one,$binding,vp3_specialist_cycle_access_v1($pdo,$one),time());
scope_check($view['commerce']['state']==='limited'&&$view['commerce']['next']>0&&!$view['commerce']['checked'],
    'the owner sees a partial review with a next check, without an error or full review credit');
$repeat(1);
$wait=static fn()=>vp3_role_waiting_v7($pdo,$scope,time());
vp3_role_accept_v3($pdo,$scope,array_column(vp3_role_rows_v3($pdo,$scope,'inspection',time()),'entry_key'),'ob1',time(),123);
scope_check(array_sum(array_column($wait(),'waiting'))===56,'a report acknowledgment cannot advance the inspection inbox');
$held=vp3_initiative_execute_v1($pdo,$one,$active,static fn()=>'{"jobs":[]}',allowDelivery:false);
scope_check(!empty($held['ok'])&&array_sum(array_column($wait(),'waiting'))===56,
    'an older assignment cannot acknowledge inspections it never received');
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$run=(int)end($plans)['id'];
$promptValid=false;
$verified=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
    static function(string $prompt)use($pdo,$repeat,$first,&$promptValid){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        if($pdo->inTransaction())throw new LogicException('Model under a transaction.');
        foreach($first as $row){
            $items=$packet['specialists'][$row['role_id']]['inspection_history']??[];
            if(count($items)!==2||!$items[0]['historical']||$items[1]['historical']
                ||array_keys($items[0])!==['at','coverage','count','historical']
                ||str_contains($prompt,$row['entry_key']))throw new LogicException('Invalid history.');
        }
        $promptValid=true;
        $repeat(2);
        return '{"jobs":[]}';
    },allowDelivery:false);
scope_check($promptValid&&$verified['ok'],'all roles supply ordered, private history outside the owner transaction');
$ids=$pdo->prepare("SELECT id FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
    AND run_id=? AND kind='inspection' AND ob1_epoch>0");
$ids->execute([...$scope,$run]);$confirmed=$ids->fetchAll(PDO::FETCH_COLUMN);
scope_check(count($confirmed)===56&&!array_diff(array_column($first,'id'),$confirmed)
    &&array_sum(array_column($wait(),'waiting'))===28,'OB1 verifies both rounds once and leaves the in-flight third round unread');
$diag=vp3_review_diagnostics_v2($pdo,$one,$binding,time());
scope_check($diag['awaiting_ob1']===28&&count(vp3_review_handoffs_v2($pdo,$one,$binding)['due'])===28
    &&!str_contains(json_encode($diag),$first[0]['entry_key']),'a new handoff stays visible after the older assignment completes');
scope_check(!scope_messages(),'inspection acknowledgments never trigger delivery');
scope_check(count($diag['decisions'])===29&&array_sum(array_column($diag['decisions'],'inspections_received'))===56
    &&array_count_values(array_column($diag['decisions'],'no_assignment_reason'))===['no_validated_decision'=>29]
    &&!array_filter(array_column($diag['decisions'],'decision_validated')),
    'empty jobs preserve 56 receipts without claiming a decision, work or delivery for any of the 29 roles');

// Force a quiet recent review with no new native reports. The receipt itself must wake OB1.
if(in_array('--urgent',$argv,true)){
    $pdo->prepare("UPDATE vp3_role_journal_v3 SET ob1_epoch=? WHERE ".VP3_ROLE_WHERE_V3."
        AND kind IN ('report','inspection') AND ob1_epoch=0")->execute([time(),...$scope]);
    $state=vp3_specialist_cycle_read_v1($pdo,1,17);
    $role='production';
    $state['specialists'][$role]=vp3_review_initial_v2($state['specialists'][$role]['stamp'],time()-301);
    $state['next_review_epoch']=time()-1;
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    vp3_specialist_cycle_write_v1($pdo,$one,17,$state);
    $pdo->commit();
    $claims=vp3_review_reserve_v2($pdo,$one,$binding,array_diff(array_keys($state['specialists']),[$role]));
    scope_check(vp3_review_discover_v2($pdo,$one,$binding,$claims,[])===[$role=>'ready']
        &&!vp3_role_due_v7($pdo,$scope,time())&&!empty(vp3_review_handoffs_v2($pdo,$one,$binding)['inspection_due']),
        'changed Production evidence is urgent while inside the ordinary batching interval');
    $before=count(scope_runs(1,17,'initiative.plan'));
    vp3_initiative_schedule_v1($pdo,$one,17);
    vp3_initiative_schedule_v1($pdo,$one,17);
    $plans=scope_runs(1,17,'initiative.plan');
    $goal=json_decode(end($plans)['goal'],true);
    scope_check(count($plans)===$before+1&&!isset($goal['ob1_inbox_v4'])
        &&in_array($role,$goal['idle_specialist_reviews'],true)&&!scope_messages(),
        'a recent plan permits exactly one immediate assessment without a separate report');
    echo "URGENT_HANDOFF_V7=PASS\n";
    return;
}
$pdo->prepare("UPDATE vp3_role_journal_v3 SET observed_epoch=? WHERE ".VP3_ROLE_WHERE_V3."
    AND kind='inspection' AND ob1_epoch=0")->execute([time()-31,...$scope]);
$pdo->prepare("UPDATE vp3_role_journal_v3 SET ob1_epoch=? WHERE ".VP3_ROLE_WHERE_V3."
    AND kind='report' AND ob1_epoch=0")->execute([time(),...$scope]);
$before=count($plans);
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');$last=end($plans);
$goal=json_decode($last['goal'],true);
scope_check(count($plans)===$before+1&&!isset($goal['ob1_inbox_v4'])&&count($goal['idle_specialist_reviews'])===28,
    'a recent unrelated review does not suppress waiting handoffs without a new report');
vp3_initiative_schedule_v1($pdo,$one,17);
scope_check(count(scope_runs(1,17,'initiative.plan'))===count($plans),'the queued batch does not spawn another plan');
$failed=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,(int)$last['id']),
    static function(){throw new RuntimeException('Interrupted model');},allowDelivery:false);
scope_check(empty($failed['ok'])&&array_sum(array_column($wait(),'waiting'))===28,
    'failed inference consumes no pending observations');
si_edit('annotation',['enabled'=>false]);
scope_check(count(vp3_review_handoffs_v2($pdo,$one,$binding)['due'])===27,
    'a revoked specialist cannot block or reach the other 27');

// Each paged reader must supply an explicit proof. The final offset alone is insufficient.
foreach(VP3_REVIEW_PAGED_V5 as $role){
    $epoch=hash('sha256',$role);
    $row=['role_epoch'=>$epoch];
    $page=static function(int $offset,int $next,string $value,bool $complete=true)use(&$row,$role,$epoch){
        $result=['role'=>$role,'coverage'=>'limited','page_complete'=>$complete,'found'=>1,
            'evidence'=>hash('sha256',$value),'source_page'=>$offset,'review_offset'=>$next];
        [$r,$row['scan_v7']]=vp3_review_scan_v7($row,$result,$epoch,time());
        $row['review_offset']=$next;
        return $r['coverage'];
    };
    $scan=static function(string $head,bool $quality=true)use($page){
        if($page(0,4,$head)!=='limited'||$page(4,8,'middle',$quality)!=='limited')throw new LogicException('Premature credit');
        return $page(8,0,'end');
    };
    scope_check($page(8,0,'end')==='limited'&&$scan('a')==='limited'&&$scan('b')==='limited'
        &&$scan('b',false)==='limited'&&$scan('b')==='limited'&&$scan('b')==='ready',
        $role.' requires contiguous, matching scans without a missing or changed page');
    $row['role_epoch']=hash('sha256','new role');
    scope_check($scan('b')==='limited',$role.' cannot reuse a scan after a generation change');
    $row=['role_epoch'=>$epoch];
    $scan('c');
    $row['scan_v7']['reference_at']=time()-VP3_INSPECTION_TTL_V7;
    scope_check($scan('c')==='limited',$role.' cannot refresh an expired first-page digest by reading a later page');
    foreach([60,300,360,361,900] as $gap){
        $clock=100000;
        $row=vp3_review_initial_v2(['id'=>$role],$clock-300);
        for($turn=1;$turn<=4;$turn++,$clock+=$gap){
            $offset=$row['review_offset']??0;
            $token=vp3_review_claim_v2($row,$clock);
            $result=['role'=>$role,'coverage'=>'limited','page_complete'=>true,'found'=>4,'more_records'=>!$offset,
                'evidence'=>hash('sha256',(string)$offset),'source_page'=>$offset,'review_offset'=>$offset?0:4];
            [$result,$proof]=vp3_review_scan_v7($row,$result,$epoch,$clock);
            if(!$token||!vp3_review_finish_v2($row,$token,$result,$clock)
                ||($turn===4)!==($row['checked_epoch']===$clock))throw new RuntimeException("$role lost page proof at $gap s");
            $row['scan_v7']=$proof;
            $row['role_epoch']=$epoch;
        }
    }
    $token=vp3_review_claim_v2($row,$clock);
    $late=$clock+VP3_REVIEW_LEASE_V2;
    scope_check(!vp3_review_finish_v2($row,$token,$result,$late)&&vp3_review_claim_v2($row,$late)!==null
        &&!isset($row['scan_v7']),$role.' completes at 60/300/360/361/900s and an expired lease invalidates progress');
}
echo "HANDOFF_V7=PASS\n";
