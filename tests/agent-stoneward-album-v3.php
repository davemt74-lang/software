<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/agent-stoneward-cases-v1.php';

$at=time();$all=['ob1'=>'ob1'];
foreach(array_keys(vp3_specialist_catalog_v1()) as $id)$all[$id]=$id;
$album=['kind'=>'album_trend','scope'=>'music','key'=>hash('sha256','release-1'),'episode'=>hash('sha256','episode'),
    'state'=>'open','intent'=>hash('sha256','ask'),'revision'=>hash('sha256','revision'),'summary'=>'Private trend',
    'question'=>'Would you like a breakdown by track?','album_title'=>'Public album','tracks'=>[[1,3,9],[2,2,5],[3,1,4],[4,2,0]],
    'evidence'=>['media'=>hash('sha256','plays'),'marketing'=>hash('sha256','registrations'),'commerce'=>hash('sha256','orders')]];
$site=['status'=>'current','scopes'=>'audience,music,store,vinyl','incomplete'=>[],'site_id'=>'s','grant'=>'g','cases'=>[$album]];
$pass=static function(array $old,array $sites,int $clock,string $presence)use($all):array{
    $input=[];
    foreach(array_diff_key($all,['ob1'=>true]) as $id){
        $keys=array_keys(vp3_site_case_reports_v1($sites,$id));
        $input[$id]=['source_pages'=>[['offset'=>0,'keys'=>$keys]],'recent_checks'=>[['at'=>$clock]],
            'attempt_epoch'=>$clock-1,'checked_epoch'=>$clock,'next_review_epoch'=>$clock+30,'coverage'=>'ready',
            'found'=>count($keys),'evidence'=>vp3_role_hash_v3($keys)];
    }
    vp3_site_case_routes_v1($input,$sites);
    return vp3_loop_reduce_v1($old,[1,17,170,'album'],$all,$input,[],[],$presence,$clock,'cron');
};
$many=$site;$many['cases']=[];
for($n=0;$n<16;$n++)$many['cases'][]=['key'=>hash('sha256','group-'.$n)]+$album;
$fact=['quote'=>'Public album showcase '.gmdate('Y-m-d',$at+172800),'source_url'=>'https://opportunity.example.org/public'];
$inputs=['research'=>[$fact],'image-generator'=>['private_abstract'],'planning'=>vp3_album_slot_v3($at,[])];
foreach(['recent'=>'chat open','away'=>'browser closed'] as $presence=>$label){
    $state=$pass([],[$many],$at,$presence);
    scope_check(count($state['roles'])===29&&count($links($state))===40&&$state['site_deferred']===8,"$label · 29 roles, 40 pending and 8 deferred");
    $urgent=$many;$urgent['cases'][]=['key'=>hash('sha256','urgent'),'state'=>'open','scope'=>'music','kind'=>'playback','revision'=>hash('sha256','fault')];
    for($n=1;$n<=4;$n++)$state=$pass(json_decode(json_encode($state),true),[$urgent],$at+32*$n,$presence);
    $delivered=$links($state);
    scope_check(count($delivered)===49&&!array_filter($delivered,static fn($x)=>!$x['completed'])
        &&count(array_unique(array_column($delivered,'site_key')))===49,"$label · urgent arrival plus all 48 assignments drain exactly once");
    $case=$album;
    vp3_album_project_v3($case,[],$inputs,$at);
    scope_check(!$case['album_results']&&count($case['evidence'])===3,"$label · early inputs confer no completion");
    $state=[];$sites=[$site];$sites[0]['cases']=[$case];
    for($n=0;$n<6;$n++){
        $now=$at+$n*32;
        $state=$pass($state,$sites,$now,$presence);
        $done=vp3_album_completed_v3($state,$now);
        $case=$album;
        vp3_album_project_v3($case,$done,$inputs,$now);
        $sites[0]['cases']=[$case];
    }
    scope_check(count($links($state))===6&&count($case['album_results'])===6&&str_contains($case['summary'],'Public lead')
        &&str_contains($case['summary'],'Private concept')&&str_contains($case['summary'],'tentative'),"$label · six independent results with dates and scoped abstract brief");
    $controls=array_diff(array_keys($all),['ob1','connected-sites',...$case['album_results']]);
    scope_check(count($controls)===21&&!array_filter($controls,static fn($id)=>vp3_site_case_reports_v1($sites,$id)),
        "$label · remaining 21 receive no album facts or credit");
    $coverage='ready';$items=vp3_site_case_sources_v1($sites,null,$coverage);$item=reset($items);
    foreach(['watch','ask','report'] as $rule){
        $rules=['rules'=>['connected-sites'=>['stoneward_activity'=>$rule]]];
        scope_check(count($items)===1&&vp3_coordination_item_route_v1($rules,$item)['action']===$rule,
            "$label · $rule retains one supported choice");
    }
    $narrow=$album;
    vp3_album_project_v3($narrow,$done,['image-generator'=>null]+$inputs,$now);
    scope_check(count($narrow['album_results'])===5&&!str_contains($narrow['summary'],'Private concept')
        &&$narrow['intent']!==$case['intent'],"$label · withdrawal invalidates affected advice only");
    $expired=$album;vp3_album_project_v3($expired,$done,$inputs,$at+259200);
    scope_check(!isset($expired['evidence']['research'])&&!str_contains($expired['summary'],'Public lead'),"$label · stale opportunity ignored");
    $held=['album_hold'=>true]+$album;vp3_album_project_v3($held,$done,$inputs,$now);
    $gated=vp3_site_case_sources_v1([['cases'=>[$held]]+$site],null,$coverage);
    scope_check(count($held['evidence'])===3&&vp3_coordination_item_route_v1(['rules'=>['connected-sites'=>['stoneward_activity'=>'ask']]],reset($gated))['action']==='watch',
        "$label · hold keeps inquiry private");
}
scope_check(vp3_album_slot_v3($at,[[$at,$at+259200]])===null,'Busy calendar never yields a review time');
$b=$site;$b['site_id']='B';$b['grant']='second';
$b['cases'][0]['key']=hash('sha256','second-site');
$changed=$site;$changed['cases'][0]['evidence']['media']=hash('sha256','corrected');
$changed['cases'][0]['revision']=hash('sha256','corrected-revision');
$partial=[];
foreach(['connected-sites','media'] as $role){
    $keys=vp3_album_unchanged_v3([$site,$b],[$changed,$b],$role);
    $partial[$role]=['coverage'=>'limited','found'=>count($keys),'source_pages'=>[['offset'=>0,'keys'=>$keys]]];
}
vp3_site_case_routes_v1($partial,[$changed,$b]);
$routes=$partial['connected-sites']['site_routes'];
scope_check(!$routes[$album['key']]['covered']&&$routes[$b['cases'][0]['key']]['verified'],
    'Concurrent change in site A retains valid site B receipt only');
$scopeOnly=['scopes'=>'music']+$site;
scope_check(vp3_site_reviewers_v2($scopeOnly,'album_trend',$album)===['media']
    &&!vp3_site_cases_v1(['scopes'=>'audience']+$site),'Music-only and audience-only grants retain independent boundaries');
$noDate=$fact;$noDate['quote']='Public album showcase soon';
scope_check(!vp3_album_opportunity_v3($noDate,'Public album',$at)&&!vp3_album_opportunity_v3($fact,'Different album',$at),
    'No inferred opportunity from another title or an undated page');
echo "AGENT_STONEWARD_ALBUM_V3=PASS\n";
