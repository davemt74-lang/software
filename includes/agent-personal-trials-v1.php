<?php
declare(strict_types=1);

/**
 * A trial is a short-lived view over an existing preference. Only its original
 * specialist can perform a permanent save. Times and results come from the server.
 */
const VP3_PERSONAL_WEEK_V1=604800;

function vp3_trial_read_v1(PDO $pdo,int $owner,int $agent,string $kind,bool $lock): array
{
    if(!in_array($kind,['operator','education'],true))throw new LogicException('Unknown trial.');
    $row=vp3_personal_setting_read_v1($pdo,$owner,$agent,$kind,'presentation_trial',$lock);
    if($row['revision']&&($row['body']['format']??null)!==1)throw new RuntimeException('Check for an update.',409);
    return $row;
}

function vp3_trial_write_v1(PDO $pdo,int $owner,int $agent,string $kind,array $row,array $body): int
{
    if($row['body']===$body)return $row['revision'];
    return vp3_personal_setting_store_v1($pdo,$owner,$agent,$kind,'presentation_trial',$row['revision'],['format'=>1]+$body);
}

function vp3_trial_phase_v1(array $t,int $now): string
{
    if(!empty($t['disabled']))return 'off';
    if(!isset($t['ticket']))return 'learning';
    if(isset($t['until']))return $now<$t['until']?'trial':'review';
    return ($t['expires']??0)>$now?'preview':'offer';
}

function vp3_trial_offer_v1(array $old,int $base,int $hits,int $total,int $now): array
{
    return ['format'=>1,'ticket'=>bin2hex(random_bytes(16)),'base'=>$base,'offered'=>$now,
        'before'=>[$hits,$total],'during'=>[0,0],'history'=>$old['history']??[]];
}

function vp3_trial_require_v1(array $t,array $input,array $phases,int $now): void
{
    if(!is_string($input['ticket']??null)||!isset($t['ticket'])||!hash_equals($t['ticket'],$input['ticket'])
        ||!in_array(vp3_trial_phase_v1($t,$now),$phases,true))
        throw new RuntimeException('Reopen the current suggestion.',409);
}

function vp3_trial_begin_v1(array $t,int $now): array
{
    unset($t['expires'],$t['preview'],$t['post']);
    $t['ticket']=bin2hex(random_bytes(16));
    $t['until']=$now+VP3_PERSONAL_WEEK_V1;
    return $t;
}

function vp3_trial_result_v1(array &$t,bool $hit): void
{
    if($t['during'][1]>=10000)return;
    $t['during'][0]+=(int)$hit;
    ++$t['during'][1];
}

/** Close the loop without recording identities, source text, answers or call details. */
function vp3_trial_end_v1(array $t,string $decision,int $now): array
{
    $event=['decision'=>$decision,'at'=>$now,'before'=>$t['before'],'during'=>$t['during']];
    if(isset($t['until']))$event['started']=$t['until']-VP3_PERSONAL_WEEK_V1;
    if(isset($t['note']))$event['note']=$t['note'];
    return ['format'=>1,'disabled'=>true,'history'=>array_slice([$event,...($t['history']??[])],0,8)];
}

function vp3_trial_summary_v1(string $kind,array $t): string
{
    [$a,$b]=$t['before'];[$c,$d]=$t['during'];
    $metric=$kind==='operator'?'Visits starting with Voicemail':'Correct practice checks';
    $out=$metric.($b?" · Before $a of $b.":' · No prior checks recorded.');
    if(!$d)return $out.' No trial activity to compare yet.';
    $out.=" During the trial $c of $d.";
    if($kind==='education')$out.=' Checks with an example are assisted.';
    if(min($b,$d)<3)return $out.' Too few observations to compare.';
    $difference=(int)round(100*($c/$d-$a/$b));
    return $out.($difference===0?' The rates were about the same.':
        ' The rate was '.abs($difference).' percentage point'.(abs($difference)===1?'':'s').($difference>0?' higher.':' lower.'))
        .' Only you can judge whether this helped.';
}

function vp3_trial_view_v1(string $kind,array $t,int $now): array
{
    $phase=vp3_trial_phase_v1($t,$now);
    $view=['phase'=>$phase,'history'=>array_map(static fn($e)=>['decision'=>$e['decision'],'at'=>$e['at'],
        'summary'=>isset($e['started'])?vp3_trial_summary_v1($kind,$e):''], $t['history']??[])];
    if(!isset($t['ticket']))return $view;
    return $view+['ticket'=>$t['ticket'],'until'=>$t['until']??0,'before'=>$t['before'],'during'=>$t['during'],
        'summary'=>isset($t['until'])?vp3_trial_summary_v1($kind,$t):'','filed'=>isset($t['note'])];
}

/** File only on an explicit request. A later review never overwrites an edited or deleted note. */
function vp3_trial_file_v1(PDO $pdo,array $user,int $aid,int $cid,string $kind,array &$t): void
{
    require_once __DIR__.'/agent-learning-knowledge-v1.php';
    if(isset($t['note'])||!vp3_learning_can_file_v1($pdo,$user))throw new RuntimeException('Knowledge unavailable.',403);
    $change=$kind==='operator'?'Voicemail first':'Worked examples first';
    $title=ucfirst($kind).' · '.$change;
    $text=$title."\n".gmdate('Y-m-d',$t['until']-VP3_PERSONAL_WEEK_V1).' to '.gmdate('Y-m-d',$t['until'])." UTC\n"
        .vp3_trial_summary_v1($kind,$t)."\nThe trial ended. The original setting applies until you choose to keep a change.";
    $folder=vp3_learning_folder_v1($pdo,$user,$aid,$cid,['id'=>hash('sha256','personal-trials-'.$aid),'title'=>'Personalization reviews']);
    $t['note']=personal_knowledge_store($user,'personal-trial:'.bin2hex(random_bytes(16)),$title,$text,'Seven-day review',$folder);
}
