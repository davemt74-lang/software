<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/agent-stoneward-album-v3.php';

// Paired controller fixtures exercise actual site projection, dispatch, persisted
// checkpoints, native routing and owner decision keys. These are controlled
// presence states, not a claim about elapsed browser, hosting or external APIs.
$release=['album_artist'=>'Synthetic Artist','rising_tracks'=>33,
    'album_claims'=>['audience'=>['signups'=>3],'vinyl'=>['paid'=>2]]]+$album;
$lead=['quote'=>'Synthetic Artist · Public album showcase '.gmdate('Y-m-d',$at+172800)]+$fact;
$optional=['research'=>[$lead]]+$inputs;
$copy=static fn($value)=>json_decode(json_encode($value,JSON_THROW_ON_ERROR),true,16,JSON_THROW_ON_ERROR);
$choice=static function(array $case)use($site):array{
    $coverage='ready';
    $items=vp3_site_case_sources_v1([['cases'=>[$case]]+$site],null,$coverage);
    return reset($items)?:[];
};
$team=static function(array $prior,array $cases,string $mode,int $when,?string $withheld=null,int $version=1)
    use($all,$site,$copy):array{
    $sites=[['cases'=>$cases]+$site];$rows=[];$epochs=$all;
    if($withheld==='ob1'||$withheld==='connected-sites')$sites=[];
    elseif($withheld!==null)unset($epochs[$withheld]);
    foreach(array_diff_key($epochs,['ob1'=>1]) as $id=>$epoch){
        $keys=array_keys(vp3_site_case_reports_v1($sites,$id));
        // One unrelated input to every specialist, including the 21 roles
        // that must remain entirely outside the release analysis.
        $keys[]=vp3_role_hash_v3(['independent',$id,$id==='media'?$version:1]);
        $rows[$id]=['source_pages'=>[['offset'=>0,'keys'=>$keys]],'recent_checks'=>[['at'=>$when]],
            'attempt_epoch'=>$when-1,'checked_epoch'=>$when,'next_review_epoch'=>$when+30,'coverage'=>'ready',
            'found'=>count($keys),'evidence'=>vp3_role_hash_v3($keys)];
    }
    vp3_site_case_routes_v1($rows,$sites);
    return vp3_loop_reduce_v1($copy($prior),[1,17,170,'album'],$epochs,$rows,[],[],$mode,$when,'cron');
};
$outcomes=[];
foreach(['recent'=>'open','away'=>'closed'] as $mode=>$stateLabel){
    $verify=static function(string $id,string $control,bool $ok)use(&$outcomes,$stateLabel){
        $key="5/$id/$stateLabel/album-boundary/$control";
        if(isset($outcomes[$key])||!$ok)throw new RuntimeException("Unexpected P5 control $key");
        $outcomes[$key]='pass';
        echo "PASS $key\n";
    };
    $local=$release;$state=[];
    for($i=0;$i<6;$i++){
        $when=$at+$i*33;
        $state=$team($state,[$local],$mode,$when);
        $receipts=vp3_album_completed_v3($state,$when);
        $local=$release;
        vp3_album_project_v3($local,$receipts,$optional,$when);
    }
    $six=['media','marketing','commerce','research','planning','image-generator'];
    scope_check(count($local['album_results'])===6&&!array_diff($six,$local['album_results'])
        &&str_contains($local['summary'],'33 rising bands'),"$stateLabel G26 six reviewers and full album count");
    $replay=$team($state,[$local],$mode,$when+33);
    $oneChoice=$choice($local);
    foreach($all as $id=>$unused){
        $blocked=$team([],[$local],$mode,$when+33,$id);
        $peer=in_array($id,$six,true);
        $reports=vp3_site_case_reports_v1([['cases'=>[$local]]+$site],$id);
        $sent=static fn($s)=>array_filter($s['exchanges'],static fn($x)=>$x['from']===$id&&!isset($x['site_proof']));
        $addressed=static fn($s)=>array_filter($s['exchanges'],static fn($x)=>$x['to']===$id&&isset($x['site_proof']));
        if($id==='ob1'){
            $allow=count($links($state))===6&&count(array_unique(array_column($links($state),'site_key')))===6
                &&vp3_coordination_item_route_v1([],$oneChoice)['action']==='watch';
            $deny=!$links($blocked)&&!$choice(['uncertain'=>true]+$local);
            $same=array_keys($state['site_seen'])===array_keys($replay['site_seen'])&&count($links($replay))===6;
        }elseif($id==='connected-sites'){
            $allow=count($reports)===1&&count($state['site_seen'])===6&&count($sent($state))===3;
            $deny=!$links($blocked)&&!$blocked['site_seen'];
            $same=$state['site_seen']===$replay['site_seen'];
        }else{
            $delivered=$addressed($state);
            $allow=count($sent($state))===3&&$state['roles'][$id]['inspections']>=1
                &&count($reports)===(int)$peer&&count($delivered)===(int)$peer
                &&(!$peer||vp3_album_verified_v3($local,$receipts,$id));
            $deny=!isset($blocked['roles'][$id])&&!$sent($blocked)&&!$addressed($blocked);
            $same=$delivered===$addressed($replay)&&$sent($state)===$sent($replay);
        }
        $verify($id,'authorized',$allow);
        $verify($id,'withheld',$deny);
        $verify($id,'replay',$same);
    }
    $other=['evidence'=>['media'=>hash('sha256','changed track mix')]+$local['evidence']]+$local;
    $changed=$team($state,[$other],$mode,$when+33);
    $native=static fn($s)=>array_filter($s['exchanges'],static fn($x)=>$x['from']==='media'&&!isset($x['site_proof']));
    scope_check($native($state)===$native($changed)&&count($links($changed))===7,
        "$stateLabel G26 only the revised site receipt gets a new assignment");
    $ordinary=$team($changed,[$other],$mode,$when+66,null,2);
    scope_check(count($native($ordinary))===6,"$stateLabel G26 unrelated Media inputs retain all permitted native routes");

    // Rotate more than 192 exchanges and load the surviving proof after restart.
    $aged=$state;
    for($i=0;$i<195;$i++)vp3_loop_send_v1($aged,'media','production','finding','changed_source',$when+1,1,"rotation-$i");
    $aged=$team($aged,[$local],$mode,$when+35);
    scope_check(count($aged['exchanges'])===192&&!$links($aged)&&vp3_album_verified_v3($local,vp3_album_completed_v3($aged,$when+35),'media'),
        "$stateLabel G22 proof survives exchange rotation");
    $expired=$when+86401;
    scope_check(!vp3_album_completed_v3($aged,$expired),"$stateLabel G22 verification has a real expiry");
    $refresh=$team($aged,[$release],$mode,$expired);
    $done=$team($refresh,[$release],$mode,$expired+33);
    $dup=$team($done,[$release],$mode,$expired+66);
    scope_check(count($links($refresh))===3&&count($links($dup))===3
        &&vp3_album_verified_v3($release,vp3_album_completed_v3($done,$expired+33),'media'),
        "$stateLabel G22 one bounded refresh per unchanged eligible proof");
    $full=array_merge($many['cases'],[$release]);
    $busy=$team($aged,$full,$mode,$expired);
    scope_check(count($links($busy))===40&&$busy['site_deferred']===11,"$stateLabel G22 full queue records deferred refresh");
    for($i=1;$i<=4;$i++)$busy=$team($busy,$full,$mode,$expired+33*$i);
    scope_check(count($links($busy))===51&&vp3_album_verified_v3($release,vp3_album_completed_v3($busy,$expired+132),'media'),
        "$stateLabel G22 deferred proof drains once across restarts");
    $early=$release;
    vp3_album_project_v3($early,$receipts,[],$when);
    $late=$choice($early);
    scope_check($late['site_intent']===$oneChoice['site_intent']&&$late['revision']!==$oneChoice['revision'],
        "$stateLabel G23 optional advice changes evidence without replacing the question");
    $different=$choice(['question'=>'May I prepare a different report?']+$local);
    scope_check($different['site_intent']!==$oneChoice['site_intent'],"$stateLabel G23 new owner action needs a fresh choice");
    $awaiting=$release;
    vp3_album_project_v3($awaiting,[],$optional,$when);
    scope_check(!$awaiting['album_results']&&!isset($awaiting['evidence']['research'])
        &&$choice($awaiting)['site_intent']===$oneChoice['site_intent'],
        "$stateLabel G22 primary factual question survives loss of optional proof without advice credit");
    $needsSource=$release;
    vp3_album_project_v3($needsSource,$receipts,['research'=>[]],$when);
    $request=$team([],[$needsSource],$mode,$when);
    $repeated=$team($request,[$needsSource],$mode,$when+33);
    $researchChecks=array_filter($links($repeated),static fn($x)=>$x['to']==='research');
    scope_check(count($researchChecks)===1&&!in_array('research',$needsSource['album_results'],true)
        &&!isset($needsSource['evidence']['research']),"$stateLabel G23 one missing-source check without advice credit");
    $empty=['album_claims'=>[]]+$release;
    vp3_album_project_v3($empty,$receipts,[],$when);
    scope_check($empty['album_results']===['media'],"$stateLabel no commercial credit on empty reviews");
    scope_check(!isset(vp3_album_candidates_v3($release,['research'=>[$fact]],$when)['research']),
        "$stateLabel a different artist cannot supply a same-title lead");
}
scope_check(count($outcomes)===174,'P5 29 authorized, withheld and replay checks in each controller state');
echo "AGENT_STONEWARD_LEADERSHIP_V1=PASS\n";
