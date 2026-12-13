<?php
declare(strict_types=1);

/** Exercise the same private review action as the contact briefing. */
function guidanceSetup(int $contact,string $kind,int $limit):array
{
    $target=['contact_id'=>$contact,'number_id'=>1];
    $brief=action('operator_review',['mode'=>'brief']+$target);
    $base=['binding'=>$brief['binding']]+$target;
    $strategy=['title'=>'Delivery details','approach'=>'Ask one short question at a time.'];
    $learn=action('operator_review',['mode'=>'strategy','strategy_id'=>'','revision'=>0]+$base+$strategy)['learning'];
    $policy=$learn['guidance'];$method=$policy['methods'][0];
    c($policy['state']==='off'&&$method['approach']===$strategy['approach'],'saving a private strategy never enables speaking');
    $approve=['mode'=>'guidance','decision'=>'approve','revision'=>$policy['revision'],'method_key'=>$method['key'],
        'call_kind'=>$kind,'call_limit'=>$limit,'pause_phrase'=>'delivery fee','approach'=>'NEVER READ CLIENT TEXT']+$base;
    foreach([['call_limit'=>0],['call_limit'=>10],['method_key'=>'forged'],['call_kind'=>'browser'],['pause_phrase'=>str_repeat('a',81)]] as $bad){
        denies(fn()=>action('operator_review',$bad+$approve),isset($bad['pause_phrase'])?422:409,'only bounded, current server choices can be approved');
    }
    denies(fn()=>action('operator_review',['binding'=>'other']+$approve),403,'mismatched contact binding cannot grant authority');
    denies(fn()=>action('operator_review',['conversation_id'=>12,'agent_id'=>7]+$approve),403,'different chat cannot issue a grant');
    $on=action('operator_review',$approve)['learning']['guidance'];
    c($on['state']==='active'&&$on['remaining']===$limit&&$on['call_kind']===$kind,'only the chosen lane is armed');
    denies(fn()=>action('operator_review',$approve),409,'stale tab cannot rearm a limit');
    return [$base,$learn['strategies'][0],$on];
}
