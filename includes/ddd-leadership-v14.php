<?php
declare(strict_types=1);

/** Passive, owner-scoped DDD observations. Values that identify work are
 * salted per run. Never put model prompts, grant keys or case text in DDD. */
function vp3_ddd_key_v14(array $run,string $kind,string $value):string
{
    return substr(hash('sha256',$run['id']."|$kind|".$value),0,20);
}

function vp3_ddd_roster_v14(array $rows,array $targets,array $off=[]):array
{
    $out=['ob1'=>['state'=>'coordinator']];
    foreach(vp3_specialist_catalog_v1() as $id=>$_){
        $row=$rows[$id]??null;
        $state=$off[$id]??(isset($targets[$id])?'due':($row!==null?'scheduled':'unknown'));
        $next=max((int)($row['next_review_epoch']??0),(int)($row['retry_epoch']??0),
            (int)($row['lease_until']??0),!empty($row['attempt_epoch'])?$row['attempt_epoch']+30:0);
        $out[$id]=['state'=>$state,'next'=>$next?:null];
    }
    return $out;
}

/** Advance pending instants before consuming any new evidence, including at
 * the final read. An old success must not satisfy a later obligation. */
function vp3_ddd_due_v14(array &$r,int $at):void
{
    if($at<$r['start']||empty($r['expected']))return;
    $at=min($at,$r['end']-1);
    if($at<$r['start'])return;
    if(!isset($r['coverage'])){
        foreach($r['expected'] as $id=>$v){
            if($id==='ob1')continue;
            $r['coverage'][$id]=['state'=>$v['state'],'due'=>0,'done'=>0,'wait'=>0,
                'next'=>$v['state']==='due'?$r['start']:($v['next']??0)];
        }
    }
    foreach($r['coverage'] as &$v){
        if(!in_array($v['state'],['due','scheduled'],true)||empty($v['next'])||$v['next']>$at||isset($v['pending']))continue;
        $v['pending']=max($r['start'],$v['next']);
        ++$v['due'];$v['next']=0;
    }
    unset($v);
}

function vp3_ddd_exchange_v14(array &$r,array $exchanges,int $now):void
{
    foreach($exchanges as $key=>$entry){
        $at=(int)($entry['at']??0);
        if($at>$now||$at>=$r['end']||!$at)continue;
        $done=(int)($entry['completed']??0);
        if($done&&$done<$r['start'])continue;
        $role=$entry['to']??'';
        if(!isset($r['expected'][$role]))continue;
        $token=vp3_ddd_key_v14($r,'handoff',(string)$key);
        if(!isset($r['obligations'][$token])&&count($r['obligations']??[])>=384){$r['proof_gap']=true;break;}
        $outcome=$done&&$done<=$now&&$done<$r['end']?($entry['outcome']??'unknown'):'pending';
        $r['obligations'][$token]=[$role,$at<$r['start'],match($outcome){
            'pending'=>'pending','withdrawn','expired','source_missing'=>'withdrawn',
            'unknown','unavailable'=>'unknown',default=>'answered'}];
    }
}

/** Observe the actual selection input before reservation. Existing data only.
 * No second catalogue scan and no DB work inside a file lock. */
function vp3_ddd_cycle_v14(array $scope,array $epochs,array $rows,array $targets,array $prior):void
{
    if(!defined('STONEFELLOW_ROOT')||!is_file(vp3_ddd_path_v10($scope[0]).'.json'))return;
    ksort($epochs);
    vp3_ddd_observe_v10($scope[0],'expect',$scope[2],$scope[1],$scope[3],0,'',[
        'access'=>vp3_role_hash_v3([$scope,$epochs]),'rows'=>$rows,'targets'=>$targets,
        'exchanges'=>$prior['exchanges']??[]]);
}

function vp3_ddd_cycle_record_v14(array &$r,int $now,string $event,array $d):void
{
    if(!isset($r['expected']))return;
    if($now<$r['start']){
        if($event==='expect'||$event==='loops'){
            foreach($d['rows']??[] as $role=>$row){
                if(!isset($r['expected'][$role])||$role==='ob1')continue;
                $next=(int)($row['next_review_epoch']??0);
                $r['expected'][$role]=['state'=>isset($d['targets'][$role])||$next<=$r['start']?'due':'scheduled','next'=>$next];
            }
        }
        return;
    }
    vp3_ddd_due_v14($r,$now);
    if($event==='expect'){
        foreach($d['targets']??[] as $role=>$_){
            if(!isset($r['coverage'][$role]))continue;
            $v=&$r['coverage'][$role];
            if(!isset($v['pending'])){++$v['due'];$v['pending']=$now;$v['next']=0;}
            unset($v);
        }
        foreach($d['rows']['connected-sites']['site_routes']??[] as $key=>$route){
            if(!empty($route['resolved']))continue;
            $role=$route['peer']??'';
            if(!isset($r['expected'][$role])||!in_array($r['expected'][$role]['state'],['due','scheduled','coordinator'],true))continue;
            $token=vp3_ddd_key_v14($r,'site',$key.'|'.($route['proof']??''));
            if(!isset($r['sites'][$token])&&count($r['sites']??[])>=256){$r['proof_gap']=true;break;}
            $r['sites'][$token]=!empty($route['verified']);
        }
    }elseif($event==='loops'){
        foreach($d['observations']??[] as $id=>$observation){
            if(!isset($r['coverage'][$id]))continue;
            $v=&$r['coverage'][$id];
            if(!isset($v['pending'])){++$v['due'];$v['pending']=$now;}
            if(in_array($observation[0]??null,['changed','same','baseline'],true)){
                ++$v['done'];
                $v['wait']=max($v['wait'],$now-$v['pending']);
                unset($v['pending']);
                $v['next']=(int)($d['rows'][$id]['next_review_epoch']??0);
                if($v['next']<=$now)$v['next']=0;
            }
            unset($v);
        }
    }
    vp3_ddd_exchange_v14($r,$d['exchanges']??[],$now);
}

function vp3_ddd_signal_v14(array &$r,string $event,array $d):void
{
    $tab=$d['tab']??null;$seq=$d['seq']??null;
    if(!is_string($tab)||!preg_match('/^[0-9a-f]{32}$/D',$tab)||!is_int($seq)||$seq<1){
        if(isset($d['tab'])||isset($r['document']))$r['signal_gap']=true;
        return;
    }
    $key=vp3_ddd_key_v14($r,'document',$tab);
    if(isset($r['document'])&&$r['document']!==$key){$r['competing_session']=true;return;}
    if(isset($r['sequence'])&&$seq!==$r['sequence']+1)$r['signal_gap']=true;
    $r['document']=$key;$r['sequence']=max($r['sequence']??0,$seq);
    $r['departed']=$event==='depart';
}

/** Keep a previous, already committed disposition when a later decision
 * supersedes it. The in-flight replacement is never recorded here. */
function vp3_ddd_prior_hold_v14(array $scope,string $id,array $previous):void
{
    if(!defined('STONEFELLOW_ROOT')||$scope[0]<1)return;
    try{
        $seen=(int)($previous['reviewed_epoch']??0);
        if($seen<=0||!is_file(vp3_ddd_path_v10($scope[0]).'.json'))return;
        vp3_ddd_store_v10($scope[0],static function(&$s)use($scope,$seen,$id,$previous){
            if(empty($s['active']))return;
            $r=&$s['active'];
            if($r['agent']!==$scope[1]||$r['chat']!==$scope[2]||$r['revision']!==$scope[3]
                ||$seen<$r['start']||$seen>=$r['end']||$r['outcome']==='interrupted')return;
            $k=vp3_ddd_key_v14($r,'hold',$id);
            if(($r['prior_holds'][$k][0]??0)>$seen)return;
            if(!isset($r['prior_holds'][$k])&&count($r['prior_holds']??[])>=256){$r['proof_gap']=true;return;}
            $r['prior_holds'][$k]=[$seen,($previous['disposition']??'')==='held'];
        });
    }catch(Throwable){vp3_ddd_observe_v10($scope[0],'save_failed',$scope[2],$scope[1]);}
}

function vp3_ddd_compare_v14(array $r,int $now):array
{
    vp3_ddd_due_v14($r,$now);
    $due=$full=$obligations=$served=0;$waiting=[];$rows=[];
    foreach($r['coverage']??[] as $role=>$v){
        $obligations+=$v['due'];$served+=$v['done'];
        if($v['due']){++$due;if($v['due']===$v['done'])++$full;}
        if(isset($v['pending']))$waiting[$role]=max(0,min($now,$r['end'])-$v['pending']);
        $rows[$role]=['due'=>$v['due'],'checked'=>$v['done'],'max_wait'=>max($v['wait'],$waiting[$role]??0)];
    }
    $requests=$pending=$coord=$coordWaiting=$withdrawn=0;
    foreach($r['obligations']??[] as [$role,$prior,$state]){
        ++$requests;
        if($role==='ob1')++$coord;
        if($state==='pending'){++$pending;if($role==='ob1')++$coordWaiting;}
        if($state==='withdrawn')++$withdrawn;
    }
    $offset=VP3_DDD_WAKE_V10-VP3_DDD_QUIET_V10;
    $visits=$commits=[];$early=$carry=$unknown=$requested=$routine=$starts=$post=0;
    foreach($r['proof']['attempts']??[] as $a){
        [$pass,$origin,$role,$claim,$start,$end,$committed]=$a;
        $created=$a[7]??0;
        if(!$created)++$unknown;
        elseif($created<$r['start'])++$carry;
        if(($a[8]??'')==='requested')++$requested;
        if(($a[8]??'')==='routine')++$routine;
        if($origin==='foreground')continue;
        $edge=($r['start']+$offset)*1000;
        if(!($a[10]??($claim>$edge&&$start>$edge))){++$early;continue;}
        if($end>=$r['end'])continue;
        ++$starts;
        if(!$committed||empty($a[9]))continue;
        $visits[$pass]=true;$commits[$a[9]]=true;
        if($created>=$r['start'])++$post;
    }
    $verified=$r['metrics']['leadership']??[];
    return ['due'=>$due,'full'=>$full,'events'=>$obligations,'served'=>$served,'waiting'=>$waiting,'roles'=>$rows,
        'coordinator'=>$coord,'coordinator_pending'=>$coordWaiting,'requests'=>$requests,'pending'=>$pending,'withdrawn'=>$withdrawn,
        'sites'=>count($r['sites']??[]),'verified_sites'=>count(array_filter($r['sites']??[])),
        'window_seconds'=>max(0,$r['end']-$r['start']-$offset),'matched_attempts'=>$starts,
        'matched_passes'=>count($visits),'matched_commits'=>count($commits),'early'=>$early,'inherited'=>$carry,
        'new_jobs'=>$post,'requested'=>$requested,'routine'=>$routine,'unknown_origin'=>$unknown,
        'leadership'=>$verified,'recall'=>null,'observer_ms'=>$r['observer_ms']??0,
        'confidence'=>!empty($r['competing_session'])?'competing_session':(!empty($r['signal_gap'])?'missing_signals':
            ($r['mode']==='closed'&&empty($r['departed'])?'exit_unconfirmed':'observed'))];
}

/** Reference data stays outside the planner. Absence of a reference set
 * means unknown recall. Each opportunity is counted by identity once. */
function vp3_ddd_reference_v14(array $expected,array $observed):array
{
    $out=['eligible'=>0,'on_time'=>0,'late'=>0,'missed'=>0,'excluded'=>0,'unsupported'=>0,'unknown'=>0];
    foreach($expected as $id=>$item){
        if(empty($item['eligible'])){++$out['excluded'];continue;}
        ++$out['eligible'];$first=$observed[$id]??null;
        if($first===null)++$out['missed'];
        elseif(empty($item['deadline']))++$out['unknown'];
        elseif($first<=$item['deadline'])++$out['on_time'];
        else ++$out['late'];
    }
    $out['unsupported']=count(array_diff_key($observed,$expected));
    $out['recall']=$out['eligible']&&!$out['unknown']?$out['on_time']/$out['eligible']:null;
    return $out;
}
