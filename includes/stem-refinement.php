<?php
declare(strict_types=1);

// Deterministic search over live, non-persistent trim auditions. Replaying
// observations server-side means the browser never supplies the proposed edit.
function stem_refine_vocal_ratio(array $levels,array $vocals): float
{
    $voice=0.0;$backing=0.0;
    foreach($levels as $id=>$level){
        if(isset($vocals[$id]))$voice+=10**($level/10);
        else $backing+=10**($level/10);
    }
    if(!$voice||!$backing)throw new RuntimeException('Measure a passage with vocals and backing stems.');
    return 10*log10($voice/$backing);
}

function stem_refine_backing(array $state,array $levels,array $vocals,array $a): array
{
    $ranges=[];$from=$a['from'];$to=$from+$a['seconds'];
    foreach($state['clips']??[] as $clip){
        if(($clip['kind']??'')!=='stem'||!empty($clip['muted']))continue;
        $start=(float)($clip['start']??0);
        $end=min($to,$start+(float)($clip['duration']??0));
        if($end>max($start,$from))$ranges[(int)$clip['stem_id']][]=[max($from,$start),$end];
    }
    $sung=[];
    foreach($vocals as $id=>$_)foreach($ranges[$id]??[] as $range)$sung[]=$range;
    $candidates=[];
    foreach($levels as $id=>$level){
        if(!isset($vocals[$id])&&stem_overlap($sung,$ranges[$id]??[]))$candidates[$id]=$level;
    }
    return $candidates;
}

function stem_refine_run(array $sources,array $media,array $state,array $request,array $memory): array
{
    $finish=static fn(string $text,?array $plan=null)=>['commands'=>[],'answer'=>$text,'preview'=>$plan,'next'=>null];
    $goal=$request['goal']??'';$target=$request['target']??null;
    $allowed=['peak'=>[-3,-6,-9],'lufs'=>[-14,-16,-18],'vocal'=>[1,2,3]];
    $trials=$request['trials']??[];
    if(!is_string($goal)||!in_array($target,$allowed[$goal]??[],true)||!is_array($trials)||!array_is_list($trials)||count($trials)>3)
        throw new RuntimeException('Choose a supported goal and at most three passes.');
    if(!$media['complete']||!empty($state['recording'])||!empty($state['live_mix']))
        throw new RuntimeException('Finish recording and load all current audio before refining.');
    $raw=(array)($request['original']??[]);
    $a=stem_whole_reading($raw);
    if(!$a||$a['seconds']>30.1)throw new RuntimeException('Measure a passage of up to 30 seconds.');
    $title=match($goal){
        'peak'=>"Headroom · $target dBFS peak",
        'lufs'=>"Lower loudness · $target LUFS",
        'vocal'=>"Vocal focus · +$target dB relative to backing"
    };
    $all=stem_whole_levels($media,$raw,$state,true);
    if(count($all)<2)return $finish('Choose a passage with at least two audible stems.');
    $levels=stem_whole_levels($media,$raw,$state);
    $names=array_column($sources,'stem_name','id');
    $rows=array_column($state['stems'],null,'id');
    $vocals=[];$initial=0;
    if($goal==='vocal'){
        foreach($sources as $row){
            $id=(int)$row['id'];
            if(isset($all[$id])&&preg_match('/vocal|\bvox\b|singer|singing/i',$row['stem_role'].' '.$row['stem_name']))$vocals[$id]=true;
        }
        $levels=stem_refine_backing($state,$levels,$vocals,$a);
        if(!$levels)return $finish('No overlap found. Select a section with a labeled vocal and backing instruments playing together.');
        $initial=stem_refine_vocal_ratio($all,$vocals);
        $needed=$target;
    }else{
        $needed=$a[$goal]-$target;
        if($needed<=.15)return $finish("$title. The original already meets this limit. No trim change needed.");
    }
    if(!$levels)return $finish('The active stems are already at the trim limit.');
    arsort($levels,SORT_NUMERIC);
    $levels=array_slice($levels,0,4,true);
    $ids=array_keys($levels);sort($ids,SORT_NUMERIC);
    $group='refine.'.$goal.'.'.$target.'.'.implode('.',$ids);
    if($vocals){$vids=array_keys($vocals);sort($vids,SORT_NUMERIC);$group.='.v.'.implode('.',$vids);}
    $prior=$memory[$group]??null;
    if(($prior['side']??null)==='A')return $finish("$title. You chose the original for this combination. Show mix preferences to forget that choice.");
    $learned=$prior?[$prior['history_id'],$prior['version']]:null;
    $revision=stem_whole_revision($state);
    $amount=min(1.5,max(.3,round($needed*.7,1)));
    $best=null;$error=$needed;$seen=[];$summary=[];$why='Three-pass limit reached.';
    for($i=0;$i<3;$i++){
        $moves=[];$labels=[];
        foreach($levels as $id=>$level){
            $old=(float)$rows[$id]['trim'];
            $cap=$prior?min($old,(float)$prior['settings'][$id]):null;
            $after=$prior&&$i===0?$cap:$old-$amount;
            $after=max(-12,$old-3,round($after,2));
            if($old-$after<.01)continue;
            $moves[]=['id'=>$id,'before'=>$old,'after'=>$after];
            $labels[]=mb_substr((string)$names[$id],0,60)." · $old → $after dB";
        }
        if(!$moves||($prior&&$i===0&&count($moves)!==count($levels))){
            $why='The saved trims are already reached. No further reduction proposed.';break;
        }
        $signature=json_encode($moves,JSON_THROW_ON_ERROR);
        if(isset($seen[$signature])){$why='No distinct adjustment remains inside the 3 dB limit.';break;}
        $seen[$signature]=true;
        $token=hash('sha256',json_encode([$media['revision'],$revision,$group,$learned,$a,$all,$summary,$i,$moves],JSON_THROW_ON_ERROR));
        if(!isset($trials[$i])){
            if(count($trials)!==$i)throw new RuntimeException('Invalid pass history.');
            return ['next'=>['moves'=>$moves,'token'=>$token,'labels'=>$labels],'best'=>$best['refinement']['pass']??0];
        }
        $trial=$trials[$i];
        $data=(array)($trial['reading']??[]);
        $b=stem_whole_reading($data);
        if(($trial['token']??null)!==$token||!$b||abs($b['from']-$a['from'])>.02||abs($b['seconds']-$a['seconds'])>.2)
            throw new RuntimeException('The passage, settings or preference changed. Start a new comparison.');
        $observed=stem_whole_levels($media,$data,$state,true);
        foreach($moves as $move)if(!isset($observed[$move['id']]))
            throw new RuntimeException('A proposed stem was silent in this pass. Choose a longer passage.');
        if(array_diff_key($all,$observed)||array_diff_key($observed,$all))
            throw new RuntimeException('The active stems changed between passes. Try again.');
        // A changed reading on an untouched channel is timing or playback
        // drift. Never award a better score for losing part of a passage.
        $untouched=array_diff_key($all,array_column($moves,null,'id'));
        foreach($untouched as $id=>$db){
            if(abs($observed[$id]-$db)>.5){
                return $finish('Playback varied by more than 0.5 dB on an unchanged stem. Try a longer passage. Kept the original.');
            }
        }
        if($goal==='vocal'){
            $gain=stem_refine_vocal_ratio($observed,$vocals)-$initial;
        }else $gain=$a[$goal]-$b[$goal];
        $distance=abs($needed-$gain);
        $summary[]=['pass'=>$i+1,'peak'=>$b['peak'],'lufs'=>$b['lufs'],'change'=>round($gain,2),'error'=>round($distance,2)];
        $safe=$b['peak']<=$a['peak']+.15&&$b['lufs']>=$a['lufs']-3.5&&$b['lufs']<=$a['lufs']+.5&&abs($b['rightPct']-$a['rightPct'])<=8;
        if(!$safe){$why='Stopped because the peak, loudness loss or stereo shift exceeded the comparison limits.';break;}
        if($distance<$error-.05&&$gain>.1){
            $error=$distance;
            $best=['kind'=>'whole','a'=>$a,'b'=>$b,'moves'=>$moves,'labels'=>$labels,'group'=>$group,
                'mix_revision'=>$revision,'learned_from'=>$learned,
                'refinement'=>['goal'=>$goal,'title'=>$title,'pass'=>$i+1,'token'=>$token]];
        }
        if($distance<=.15){$why='Target reached within 0.15 '.($goal==='lufs'?'LU':'dB').'.';break;}
        if($gain<=.05){$why='No measurable progress. Stopped early.';break;}
        // Scale the next reduction by the actual response, always relative to A.
        $applied=array_sum(array_map(static fn($m)=>$m['before']-$m['after'],$moves))/count($moves);
        $amount=round(max(.1,min(3,$applied*$needed/$gain)),1);
    }
    if(count($summary)!==count($trials))throw new RuntimeException('Unexpected extra pass.');
    if(!$best)return $finish("$title. $why Kept the original.");
    $best['refinement']['passes']=$summary;
    $pass=$best['refinement']['pass'];$b=$best['b'];
    $metric=$goal==='vocal'?'Relative vocal level changed by '.$summary[$pass-1]['change'].' dB before bus effects. ':'';
    $text="$title. Pass $pass was closest to the goal. $metric$why\nPeak {$a['peak']} → {$b['peak']} dBFS · Loudness {$a['lufs']} → {$b['lufs']} LUFS.";
    if($prior)$text.=" Started from your saved combination.";
    return $finish($text."\n".implode("\n",$best['labels'])."\nNo changes applied.",$best);
}
