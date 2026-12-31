<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';

/** A dispatch is diagnostic evidence only. Never treat an attempt as a
 * receipt, or use DDD as the job's durable idempotency record. */
function vp3_ddd_dispatch_v30(int $uid,array $binding,string $stage,array $meta):void
{
    if($uid<=0||empty($binding['conversation_id'])||!isset($binding['agent_id'],$binding['revision']))return;
    vp3_ddd_observe_v10($uid,'dispatch',(int)$binding['conversation_id'],(int)$binding['agent_id'],
        (string)$binding['revision'],0,'',['stage'=>$stage]+$meta);
}

function vp3_ddd_dispatch_record_v30(array &$r,int $now,array $d):void
{
    $stage=$d['stage']??'';
    $role=$d['role']??'ob1';
    if(!is_string($role)||!isset($r['expected'][$role]))return;
    $origin=$d['origin']??'';
    if(!in_array($origin,['timer','cron','cloud','wake','continuation','foreground'],true))$origin='other';
    if($stage==='turn'){
        $clock=&$r['dispatch_clock'][$origin];
        if(($clock['last']??0)===$now)return;
        $clock['first']??=$now;
        $clock['last']=$now;
        $clock['turns']=1+($clock['turns']??0);
        $interval=(int)($d['interval_seconds']??0);
        if($interval>0&&$interval<=86400)$clock['interval']=$interval;
        return;
    }
    if(!in_array($stage,['start','unresolved','receipt'],true))return;
    $operation=$d['operation']??'';
    $attempt=(int)($d['attempt']??0);
    if(!is_string($operation)||$operation===''||$attempt<1){$r['proof_gap']=true;return;}
    $ref=vp3_ddd_key_v14($r,'operation',$operation);
    $key=$ref.'.'.$attempt;
    // Never evict an unresolved attempt to make room for later work.
    if(!isset($r['dispatch'][$key])&&count($r['dispatch']??[])>=160){$r['proof_gap']=true;return;}
    $e=&$r['dispatch'][$key];
    if(($e['stage']??'')==='receipt'||($stage==='start'&&isset($e)))return;
    if(!$e){
        $claim=(int)floor(1000*(float)($d['claimed_at']??0));
        $start=(int)floor(1000*(float)($d['started_at']??0));
        $e=['role'=>$role,'operation'=>$ref,'attempt'=>$attempt,'origin'=>$origin,
            'claim_ms'=>$claim,'start_ms'=>$start,'saw_start'=>$stage==='start',
            'kind'=>match($d['capability']??''){'initiative.plan'=>'plan','initiative.prepare'=>'prepare',default=>'other'}];
        if($stage!=='start'&&$start>=$r['start']*1000)$r['proof_gap']=true;
    }
    $e['at']=$now;
    $e['stage']=$stage;
    // A denied replay of the same claim cannot erase an already returned response.
    $levels=['unknown'=>0,'none'=>1,'requested'=>2,'returned'=>3];
    $provider=$d['provider']??'unknown';
    if(!is_string($provider)||!isset($levels[$provider]))$provider='unknown';
    if($levels[$provider]>=$levels[$e['provider']??'unknown'])$e['provider']=$provider;
    $e['confirmed']=!empty($e['confirmed'])||($d['cloud_confirmed']??false)===true;
    $e['outcome']=in_array($d['outcome']??'',['completed','failed','pending','unknown','retry','duplicate'],true)?$d['outcome']:'unknown';
}

/** Summarize the complete roster, independently of clock validity. Use
 * committed reads to satisfy obligations and never infer a paid call from
 * a source check, a planning turn or a management rule evaluation. */
function vp3_ddd_reliability_v30(array $r,int $now):array
{
    $rows=[];$served=$partial=$absent=$pending=$due=$rules=$reviewed=0;
    $until=min($now,$r['end']);
    $clocks=$r['dispatch_clock']??[];
    $lastTurn=0;
    foreach($clocks as $origin=>&$clock){
        if(in_array($origin,['timer','cron','cloud'],true))$lastTurn=max($lastTurn,$clock['last']);
        $interval=$clock['interval']??0;
        $clock['expected']=$interval?(int)ceil(max(0,$until-$r['start'])/$interval):null;
        $clock['missed']=$interval?max(0,$clock['expected']-$clock['turns']):null;
    }
    unset($clock);
    $operations=array_values($r['dispatch']??[]);
    foreach($operations as $e){
        if($e['stage']!=='receipt'||$e['outcome']==='unknown')++$pending;
    }
    foreach(($r['expected']??[]) as $id=>$expected){
        $m=$r['metrics']['roles'][$id]??[];
        $v=$r['leadership']['roles'][$id]??[];
        $s=$r['service'][$id]??[];
        $needs=$v['due']??0;$done=$v['checked']??0;
        $state=$expected['state']??'unknown';
        $available=($m['eligible']??true)===true;
        if($id!=='ob1'&&$needs){
            ++$due;
            if($available&&$done===$needs){$state='served';++$served;}
            elseif($available&&($done||$s)){$state='partial';++$partial;}
            else{$state='unconfirmed';++$absent;}
        }
        $evaluated=$m['rule_at']??null;
        $decision=$m['review']['at']??null;
        if($evaluated)++$rules;
        if($id!=='ob1'&&($m['validated']??0)>0)++$reviewed;
        $finding=$m['finding_at']??null;
        $rows[$id]=['state'=>$state,'due'=>$needs,'checked'=>$done,
            'offered'=>max(0,($s['due']??0)-($s['budget']??0)),
            'skipped'=>($s['budget']??0)+($s['unreserved']??0),'inspected_at'=>$m['fresh_at']??null,
            'rule_at'=>$evaluated,'review_at'=>$decision,'calls'=>$m['calls']??null,'saved'=>$m['completed']??null,
            'posts'=>$m['posted']??null,'holds'=>$m['held']??null,
            'finding_age'=>$finding?max(0,$until-$finding):null,
            'waiting_after_turn'=>$finding&&$lastTurn>$finding&&(!$decision||$decision<$finding),
            'next_at'=>$m['next_hold_check']??($r['coverage'][$id]['next']??null)];
    }
    $specialists=count($rows)-(int)isset($rows['ob1']);
    return ['specialists'=>$specialists,'due'=>$due,'served'=>$served,'partial'=>$partial,
        'unconfirmed'=>$absent,'evaluated'=>$rules,'reviewed'=>$reviewed,'unresolved'=>$pending,
        'complete'=>$served===$specialists&&isset($rows['ob1'])
            &&!array_diff_key(vp3_specialist_catalog_v1(),$rows)&&!$pending&&empty($r['proof_gap'])
            &&isset($r['metrics']['totals'])&&empty($r['metrics']['partial']),
        'rows'=>$rows,'turns'=>$clocks,'operations'=>$operations];
}
