<?php
declare(strict_types=1);

function vp3_location_memory_chat_plan_v1(string $text):?array
{
    if(preg_match('/^where did (?:we|i) stop(?: on the way (home|to .{1,80}))?(?: last time| on (?:my|our) last trip)$/iu',$text,$m)){
        $target=trim($m[1]??'');
        return ['action'=>'tripstops','target'=>preg_replace('/^to /iu','',$target)];
    }
    if(preg_match('/^(?:show|list)(?: me)? (?:my )?(?:confirmed (?:trip )?stops|stops on (?:my|our) last trip)$/iu',$text))
        return ['action'=>'tripstops','target'=>''];
    if(preg_match('/^(?:show|list)(?: me)? (?:my )?(?:remembered trips|trip memories|saved trip summaries)$/iu',$text))
        return ['action'=>'tripsummary','target'=>''];
    if(preg_match('/^(?:(?:show|list)(?: me)? (?:my )?saved stops|what stops have i saved)$/iu',$text))
        return ['action'=>'tripsaved','target'=>''];
    return null;
}

function vp3_location_memory_chat_kind_v1(string $link):?string
{
    return ['tripstops'=>'visit','tripsummary'=>'summary','tripsaved'=>'saved'][$link]??null;
}

/** Private Chat stores only selected evidence IDs. Read-time projection honors Forget and expiry. */
function vp3_location_memory_chat_snapshot_v1(PDO $pdo,int $owner,array $plan,int $now):array
{
    $link=$plan['action'];
    $kind=vp3_location_memory_chat_kind_v1($link);
    $rows=vp3_location_memory_rows_v1($pdo,$owner,$kind,$now);
    if($kind==='visit'){
        $target=$plan['target'];
        $rows=array_values(array_filter($rows,static fn(array $row):bool=>$row['ended_epoch']!==null
            &&($target===''||mb_strtolower($row['destination_label'])===mb_strtolower($target))));
        if($rows){
            $ref=$rows[0]['trip_ref'];
            $rows=array_reverse(array_values(array_filter($rows,static fn(array $row):bool=>$row['trip_ref']===$ref)));
        }
    }
    return [json_encode(array_column(array_slice($rows,0,10),'memory_ref'),JSON_THROW_ON_ERROR),$link];
}

function vp3_location_memory_chat_label_v1(string $value):string
{
    $label=vp3_phone_arrival_chat_label_v1($value);
    $label=preg_replace('~https?://\S+~iu','',$label)??'';
    return trim(str_replace(['[',']','*','`','_','!','<','>'],['(',')','','',' ','','',''],$label))?:'saved place';
}

function vp3_location_memory_chat_answer_v1(PDO $pdo,array $turn,int $now):string
{
    $kind=vp3_location_memory_chat_kind_v1($turn['map_link']);
    $refs=json_decode($turn['answer'],true);
    if(!is_array($refs)||!array_is_list($refs)||count($refs)>10||array_filter($refs,static fn($ref):bool=>!vp3_phone_trip_controls_ref_v1($ref)))
        return 'This Location memory answer is unavailable.';
    if(!$refs)return match($kind){
        'visit'=>'There are no confirmed stops for that completed trip. Use **We stopped here** during a trip to remember a visit.',
        'summary'=>'You haven’t remembered any completed trips. Use **Remember this trip** in Trip History.',
        'saved'=>'You haven’t saved any On the Way stops yet.',
    };
    $rows=vp3_location_memory_rows_v1($pdo,(int)$turn['owner_user_id'],$kind,$now,$refs);
    if(!$rows)return 'Those Location memories are no longer available.';
    if($kind==='visit')return 'On the trip to **'.vp3_location_memory_chat_label_v1($rows[0]['destination_label']).'**, you confirmed stopping at '
        .implode(', ',array_map(static fn(array $row):string=>vp3_location_memory_chat_label_v1($row['label']),$rows)).'.';
    if($kind==='summary')return "Trips you asked me to remember\n".implode("\n",array_map(static fn(array $row):string=>'• '
        .vp3_location_memory_chat_label_v1($row['destination_label']).' · '.max(1,(int)round(($row['ended_epoch']-$row['started_epoch'])/60)).' min',$rows));
    return "Stops you saved\n".implode("\n",array_map(static fn(array $row):string=>'• '.vp3_location_memory_chat_label_v1($row['label']),$rows));
}
