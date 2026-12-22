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

// Force a quiet recent review with no new native reports. The receipt itself must wake OB1.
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
}
echo "HANDOFF_V7=PASS\n";
