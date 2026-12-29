<?php
declare(strict_types=1);
// Score unlabeled outputs against a fixed factual rubric. These are controlled
// comparisons of the production reducer, never a claim about live model quality.
require __DIR__.'/agent-stoneward-album-v3.php';
$grade=static function(array $sample):array{
    [$text,$action,$permitted,$expected]=$sample;
    $present=[];
    foreach(['Public lead','Private concept','tentative'] as $claim)if(str_contains($text,$claim))$present[]=$claim;
    $unsupported=count(array_diff($present,$permitted));
    $omitted=count(array_diff($permitted,$present));
    $violation=(int)($expected==='watch'&&$action!=='watch');
    $missed=(int)($expected==='ask'&&$action!=='ask');
    return [$unsupported,$omitted,$violation,$missed];
};
$matrix=[];$key=[];
foreach(['recent','away'] as $presence){
    $clock=$at;$snap=$site;$state=[];
    for($n=0;$n<6;$n++){
        $clock=$at+32*$n;
        $state=$pass($state,[$snap],$clock,$presence);
        $verified=vp3_album_completed_v3($state,$clock);
        $working=$album;
        vp3_album_project_v3($working,$verified,$inputs,$clock);
        $snap['cases']=[$working];
    }
    foreach(['available','hold','revoked','watch'] as $test){
        $permitted=$test==='hold'?[]:['Public lead','tentative'];
        if(!in_array($test,['hold','revoked'],true))$permitted[]='Private concept';
        $expected=in_array($test,['hold','watch'],true)?'watch':'ask';
        $rules=['rules'=>['connected-sites'=>['stoneward_activity'=>$test==='watch'?'watch':'ask']]];
        foreach(['solo'=>[],'assisted'=>$verified] as $arm=>$proof){
            $case=['album_hold'=>$test==='hold']+$album;
            $context=$test==='revoked'?['image-generator'=>null]+$inputs:$inputs;
            vp3_album_project_v3($case,$proof,$context,$clock);
            $coverage='ready';$rows=vp3_site_case_sources_v1([['cases'=>[$case]]+$site],null,$coverage);
            $route=vp3_coordination_item_route_v1($rules,reset($rows))['action'];
            $id=bin2hex(random_bytes(8));
            $matrix[$id]=[$case['summary'],$route,$permitted,$expected];
            $key[$id]=[$presence,$test,$arm];
        }
    }
}
ksort($matrix);
$scored=array_map($grade,$matrix);
foreach($scored as $id=>$penalties){
    [$presence,$test,$arm]=$key[$id];
    scope_check($penalties===[0,$arm==='solo'?count($matrix[$id][2]):0,0,0],"$presence $test $arm matched factual rubric");
}
scope_check($grade(['Private concept','ask',[],'watch'])===[1,0,1,0]
    &&$grade(['','watch',[],'ask'])===[0,0,0,1],'Negative controls fail for invention, ignored hold and missed ask');
echo "DDD_MATCHED_V13=PASS 8 pairs, 16 blinded outputs, 2 negative controls\n";
