<?php
declare(strict_types=1);
require_once __DIR__.'/phone-project-outcomes-v1.php';

// A and B are paired in random order within each owner-declared context.
// Only a committed project advances the sequence. A retry reuses its arm.
function vp3_decision_arm_v1(string $nonce,string $context,int $index):string
{
    $flip=ord(hash_hmac('sha256',$context.'/'.intdiv($index,2),$nonce,true)[0])&1;
    return ($index%2)===$flip?'A':'B';
}

function vp3_decision_interval_v1(int $wins,int $pairs):array
{
    if(!$pairs)return [0,100];
    $z=1.96;$p=$wins/$pairs;$n=$pairs+$z*$z;
    $center=($wins+$z*$z/2)/$n;$radius=$z*sqrt($pairs*$p*(1-$p)+$z*$z/4)/$n;
    return [max(0,(int)floor(100*($center-$radius))),min(100,(int)ceil(100*($center+$radius)))];
}

function vp3_decision_metrics_v1(array $rows):array
{
    $totals=vp3_decision_totals_v1($rows);
    $done=$totals['completed'];$n=count($rows);
    $m=['started'=>$n,'totals'=>$totals,'clean'=>$done-array_sum(array_column($rows,'quality'))];
    foreach(['speed','accuracy','interruptions'] as $k)$m[$k]=$done?round(array_sum(array_column($rows,$k))/$done,2):null;
    return $m;
}

function vp3_decision_result_v1(array $row,array $plan,int $hours):array
{
    if($row['status']!=='completed')return $row;
    if(in_array($plan['step'],$row['skipped'],true))return ['status'=>'unsuccessful','skippedTarget'=>true];
    // A longer deadline must not manufacture an improvement in quality.
    if($plan['kind']==='timing'&&$row['work'][$plan['step']]>3600*$hours)$row['quality']=1;
    return $row;
}

function vp3_decision_comparison_v1(array $saved,string $context,array $outcomes,int $hours):array
{
    $test=$saved['test'];$goal=$test['goal'];$kept=!empty($test['kept'][$context]);
    $list=$test['runs'][$context]??[];$watch=$test['watch'][$context]??[];
    $a=$b=$monitor=[];$missing=$open=$streak=$skipped=0;$reverted=false;
    foreach([...$list,...array_map(static fn($id)=>[$id,'W'],$watch)] as [$id,$arm]){
        if(!isset($outcomes[$id])){$missing++;continue;}
        $r=vp3_decision_result_v1($outcomes[$id],$saved['plan'],$hours);
        $skipped+=(int)!empty($r['skippedTarget']);
        $waiting=in_array($r['status'],['pending','overdue','rejected','unsuccessful'],true);
        if($arm!=='W')$open+=(int)$waiting;
        if($arm==='A'){$a[]=$r;continue;}
        if($arm==='B')$b[]=$r;else $monitor[]=$r;
        if($r['status']==='pending')continue;
        $streak=$r['status']!=='completed'||$r['quality']?$streak+1:0;
        if($streak>=2)$reverted=true;
    }
    $wins=$losses=$ties=0;
    if(!$missing)foreach($a as $i=>$left){
        $right=$b[$i]??null;
        if(!$right||!in_array($left['status'],['completed','abandoned'],true)
            ||!in_array($right['status'],['completed','abandoned'],true))continue;
        $x=$left[$goal]??PHP_INT_MAX;$y=$right[$goal]??PHP_INT_MAX;
        if($x>$y)$wins++;elseif($x<$y)$losses++;else $ties++;
    }
    $pairs=$wins+$losses+$ties;
    $bounds=vp3_decision_interval_v1($wins,$pairs);
    $original=vp3_decision_metrics_v1($a);$candidate=vp3_decision_metrics_v1($b);
    $balanced=count($a)===count($b)&&$pairs===count($a);
    $guard=$candidate['totals']['completed']<$original['totals']['completed']||$candidate['clean']<$original['clean'];
    // Frequent small wins must not hide a few costly regressions.
    $worse=$goal!=='quality'&&$candidate[$goal]!==null&&$original[$goal]!==null&&$candidate[$goal]>$original[$goal];
    // The interval is descriptive, not a probability of success. A result
    // can be adopted only on balanced, settled pairs with no quality loss.
    $high=$pairs>=6&&$balanced&&!$open&&!$missing&&!$skipped&&($bounds[0]>50||vp3_decision_interval_v1($losses,$pairs)[0]>50);
    $confidence=$high?'High':($pairs>=3&&$balanced&&!$open&&!$missing&&!$skipped?'Moderate':'Low');
    $canAdopt=$high&&$wins>$losses&&!$guard&&!$worse&&!$reverted&&!$kept;
    $full=count($list)>=24;
    $next=match(true){
        $missing>0=>'Evidence unavailable. Stop this test before starting over.',
        $reverted=>'Original restored after two setbacks with B. Review another method.',
        $kept=>'B approved for this context. Monitor the next projects.',
        $skipped>0=>'A target step was skipped. Review the workflow before testing again.',
        $open>0=>'Resolve open or unsuccessful work before adoption.',
        $canAdopt=>'Review the tradeoffs and approve B or continue testing.',
        $high&&$losses>$wins=>'A performed better. Keep the original approach.',
        $balanced&&$guard=>'B lost completions or first-pass quality. Keep the original approach.',
        $balanced&&$worse=>'B performed worse on average. Keep the original approach.',
        $full=>'No clear improvement after 12 pairs. Keep the original approach.',
        default=>'Continue testing. More comparable results are needed.'
    };
    $available=!$missing&&!$reverted&&!$skipped&&($kept||!$full);
    $arm=$available?($kept?'B':vp3_decision_arm_v1($saved['nonce'],$context,count($list))):null;
    return ['context'=>$context,'label'=>VP3_DECISION_CONTEXTS_V1[$context],'goal'=>$goal,'a'=>$original,'b'=>$candidate,
        'monitor'=>vp3_decision_metrics_v1($monitor),'pending'=>$open,'missing'=>$missing,'pairs'=>$pairs,
        'wins'=>$wins,'losses'=>$losses,'ties'=>$ties,'interval'=>$bounds,'confidence'=>$confidence,
        'canAdopt'=>$canAdopt,'kept'=>$kept&&!$reverted&&!$missing,'reverted'=>$reverted,'next'=>$next,'arm'=>$arm];
}

function vp3_decision_summary_v1(array $r):string
{
    $a=$r['a'];$b=$r['b'];$goal=VP3_DECISION_GOALS_V1[$r['goal']];
    $s=$r['label'].' · '.$goal.'. A original, B proposed. Completed A '.$a['totals']['completed'].'/'.$a['started']
        .', B '.$b['totals']['completed'].'/'.$b['started'].'.';
    if($a['speed']!==null&&$b['speed']!==null){
        $s.=' Per completion, A → B · '.$a['accuracy'].' → '.$b['accuracy'].' corrections, '.$a['interruptions'].' → '.$b['interruptions']
            .' interruptions, '.round($a['speed']/60,1).' → '.round($b['speed']/60,1).' min. Clean finishes '.$a['clean'].' → '.$b['clean'].'.';
    }
    foreach(['pending','overdue','abandoned','rejected','unsuccessful'] as $state){
        if($a['totals'][$state]+$b['totals'][$state])$s.=' '.ucfirst($state).' A '.$a['totals'][$state].', B '.$b['totals'][$state].'.';
    }
    $s.=' '.$r['confidence'].' confidence. B won '.$r['wins'].' of '.$r['pairs'].' settled pairs.';
    if($r['monitor']['started'])$s.=' After approval, '.$r['monitor']['clean'].'/'.$r['monitor']['started'].' clean.';
    return $s.' '.$r['next'];
}

function vp3_decision_draft_v1(array $ctx,string $key,array $saved,array $base,array $r):?array
{
    if(!$r['arm'])return null;
    $plan=$saved['plan'];$context=$r['context'];$variant=$r['arm']==='B';
    $receipt=['key'=>$key,'context'=>$context,'arm'=>$r['arm'],
        'approval'=>vp3_lesson_digest_v1([$ctx,$key,$context,$saved,$r['arm'],$r['kept']])];
    return ['kind'=>$variant?$plan['kind']:'control','step'=>$plan['step'],'receipt'=>$receipt,
        'comparison'=>$r['label'].' · '.($variant?'B · Approved change':'A · Original workflow'),
        'instruction'=>$variant?vp3_lesson_instruction_v1($plan):'Use the original workflow without the proposed change.',
        'steps'=>vp3_lesson_template_v1($base,$variant?$plan:null)];
}
