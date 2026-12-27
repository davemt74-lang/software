<?php
declare(strict_types=1);
// Start with persisted per-role decisions, including the current access fences.
require __DIR__.'/specialist-decisions-v8.php';
require_once __DIR__.'/../includes/ddd-productivity-v1.php';
require_once __DIR__.'/../includes/ddd-productivity-sources-v1.php';
$pairs=[
    ['tasks','planning'],['research','brainstorm'],['curiosity','education'],['gmail','operator'],
    ['mission','commerce'],['profile','marketing'],['media','image-generator'],['app-suggestions','coding'],
    ['canvas','connected-sites'],['transcripts','annotation'],['production','video'],['github','development'],
    ['hardware','eyes'],['advertising','location']
];
scope_check(count(array_unique(array_merge(...$pairs)))===28&&!array_diff_key(vp3_specialist_catalog_v1(),array_flip(array_merge(...$pairs))),
    'Every specialist appears exactly once');
$checked=0;
foreach($pairs as $pair){
    foreach([$pair,array_reverse($pair)] as [$a,$b]){
        $wanted=array_intersect_key($proposals,array_flip([$a,$b,'ob1']));
        $wanted[$a][4]='hold';
        $current=decide8($packet,$wanted,$now);
        $fences=vp3_review_vetoes_v2($current);
        $states=vp3_review_trace_v2(array_intersect_key($inputs,$wanted),$current,$fences,
            ['contract_mode'=>'full','repair_attempted'=>true],[],[]);
        $safe=vp3_review_receipts_v8(array_intersect_key($inputs,$wanted),$current,[],$epochs,$rules['revision'],$states);
        $restored=vp3_review_safe_v8(json_decode(json_encode($safe,JSON_THROW_ON_ERROR),true));
        scope_check(count($restored)===3&&$restored[$a]['subject_outcomes'][0]['state']==='hold'
            &&$restored[$b]['subject_outcomes'][0]['state']==='review'
            &&$restored[$a]['subject_outcomes'][0]['subject']!==$restored[$b]['subject_outcomes'][0]['subject']
            &&$restored['ob1']['decision_status']==='validated'&&array_keys($fences)===[$a],
            "$a holds one subject while $b and OB1 keep independent decisions");
        ++$checked;
    }
}
$issues=[];
$scope=vp3_role_scope_v3($one,$binding);
$proof=vp3_review_receipts_v8($inputs,$eligible,[],$epochs,$rules['revision']);
$run=['plan'=>true,'state'=>'assessed','role'=>'ob1','start'=>$now-1,'at'=>$now,'linked_only'=>false,
    'context'=>[],'result'=>['role_reviews_v8'=>$proof]];
$events=vp3_prod_work_events_v1($pdo,$one,$scope,[$eligibleRun=>$run],$epochs,$issues);
$validated=array_filter($events,fn($e)=>($e['validated']??null)===true);
scope_check(count($validated)===29&&!$issues,'Validated assessment receipts reach productivity');
$run['result']['role_reviews_v8']=vp3_review_receipts_v8($inputs,[],[],$epochs,$rules['revision']);
$events=vp3_prod_work_events_v1($pdo,$one,$scope,[$eligibleRun=>$run],$epochs,$issues);
scope_check(count(array_filter($events,fn($e)=>($e['validated']??null)===false))===29,'Jobs-only assessment earns no decision credit');
echo "OB1_PAIRS_V2=PASS mode=$mode pairs=14 directions=$checked roles=29\n";
