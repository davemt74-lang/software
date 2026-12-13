<?php
declare(strict_types=1);

// Transient PCM stays in the editor. Accept only bounded browser observations.
function stem_whole_reading(array $data): ?array
{
    $bounds=['from'=>[0,86400],'seconds'=>[.4,60.1],'peak'=>[-120,60],'lufs'=>[-70,60],'rightPct'=>[0,100]];
    $out=[];
    foreach($bounds as $key=>[$min,$max]){
        $v=$data[$key]??null;
        if(!(is_int($v)||is_float($v))||!is_finite($v)||$v<$min||$v>$max)return null;
        $out[$key]=round($v,2);
    }
    return $out;
}

function stem_whole_revision(array $state): string
{
    return hash('sha256',json_encode([stem_mix_revision($state),$state['master']??[],$state['loop']??[],$state['tempo']??0],JSON_THROW_ON_ERROR));
}

function stem_whole_memory(PDO $pdo,int $uid,int $song,int $agent,int $conversation,array $media): array
{
    if(!$media['complete'])return [];
    $q=$pdo->prepare("SELECT h.id,h.command_json FROM agent_studio_history h JOIN agent_studio_sessions s ON s.id=h.session_id
        WHERE h.user_id=? AND s.user_id=? AND s.track_id=? AND h.role='assistant' AND h.status='success'
        AND h.command_json LIKE '%\"whole_choice\"%' ORDER BY h.id DESC LIMIT 200");
    $q->execute([$uid,$uid,$song]);
    $seen=[];$out=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $r=json_decode($row['command_json'],true);
        if(($r['agent_id']??-1)!==$agent||($r['conversation_id']??-1)!==$conversation||
            ($r['media']['revision']??null)!==$media['revision']||empty($r['whole_review']))continue;
        $review=$r['whole_review'];$key=$review['group'];
        if(isset($seen[$key]))continue;
        $seen[$key]=true;
        if(($r['whole_choice']??'')!=='remember')continue;
        $out[$key]=$review+['history_id'=>(int)$row['id'],'version'=>$r['whole_version']];
    }
    return $out;
}

function stem_whole_save(PDO $pdo,int $uid,int $song,int $agent,int $conversation,array $input,array $media): array
{
    $id=(int)($input['history_id']??0);$choice=$input['choice']??'';
    $q=$pdo->prepare("SELECT h.command_json FROM agent_studio_history h JOIN agent_studio_sessions s ON s.id=h.session_id
        WHERE h.id=? AND h.user_id=? AND s.user_id=? AND s.track_id=? AND h.role='assistant' AND h.status='success'");
    $q->execute([$id,$uid,$uid,$song]);
    $original=$q->fetchColumn();$r=json_decode((string)$original,true);
    if(empty($r['whole_review'])||$r['agent_id']!==$agent||$r['conversation_id']!==$conversation||
        !in_array($choice,['remember','forget'],true)||($input['version']??-1)!==($r['whole_version']??0))
        throw new RuntimeException('Mix choice expired. Review the latest preferences.');
    if($choice==='remember'&&(!$media['complete']||$r['media']['revision']!==$media['revision']))
        throw new RuntimeException('Reload current audio before saving this choice.');
    $r['whole_choice']=$choice;$r['whole_version']=($r['whole_version']??0)+1;
    $u=$pdo->prepare('UPDATE agent_studio_history SET command_json=? WHERE id=? AND user_id=? AND command_json=?');
    $u->execute([json_encode($r,JSON_THROW_ON_ERROR),$id,$uid,$original]);
    if($u->rowCount()!==1)throw new RuntimeException('Mix choice changed. Reload Studio.');
    return ['choice'=>$choice,'version'=>$r['whole_version']];
}

// Only use audible, currently authorized stem taps. Some may be at the
// trim floor and still contribute to a vocal comparison.
function stem_whole_levels(array $media,array $data,array $state,bool $includeFloor=false): array
{
    $rows=array_column($state['stems']??[],null,'id');
    $solo=(bool)array_filter($rows,static fn($row)=>!empty($row['solo']));
    $buses=array_column($state['buses']??[],null,'key');
    $levels=[];
    foreach($media['states'] as $id=>$status){
        $level=$data['levels'][$id]??null;$row=$rows[$id]??[];
        $bus=$buses[$row['route']??'direct']??[];
        if(!empty($bus['muted'])||($bus['volume']??1)<=0)continue;
        if(!(is_int($level)||is_float($level))||!is_finite($level)||$level< -60||$level>60||
            !empty($row['muted'])||($solo&&empty($row['solo']))||($row['volume']??0)<=0||
            !is_numeric($row['trim']??null)||$row['trim']< ($includeFloor?-12:-11.5)||$row['trim']>12)continue;
        $levels[$id]=$level;
    }
    return $levels;
}

function stem_whole_plan(array $sources,array $media,array $data,array $state,array $memory): array
{
    $answer=static fn($text,$preview=null)=>['answer'=>$text,'preview'=>$preview,'commands'=>[]];
    if(!$media['complete'])return $answer("Only {$media['ready']} of {$media['expected']} sources are confirmed ready. Retry missing audio first.");
    if(!empty($state['recording'])||!empty($state['live_mix']))return $answer('Finish recording before measuring the mix.');
    $a=stem_whole_reading($data);
    if(!$a)return $answer('Measure a playing passage with audible master output first.');
    $report="Master from {$a['from']}s for {$a['seconds']}s · {$a['peak']} dBFS sample peak · {$a['lufs']} LUFS · {$a['rightPct']}% right energy.";
    $rows=array_column($state['stems']??[],null,'id');
    $names=array_column($sources,'stem_name','id');
    $levels=stem_whole_levels($media,$data,$state);
    if(count($levels)<2)return $answer($report.' Fewer than two eligible stems were active in this passage. Try a denser passage.');
    arsort($levels,SORT_NUMERIC);
    $highest=reset($levels);
    $levels=array_slice(array_filter($levels,static fn($v)=>$v>=$highest-12),0,4,true);
    if(count($levels)<2)return $answer($report.' Only one stem dominated this passage. Try a single-track adjustment.');
    if($a['peak']<=-3&&$a['lufs']<=-14)return $answer($report.' This passage already has headroom. No group reduction suggested.');
    $ids=array_keys($levels);sort($ids,SORT_NUMERIC);$group=implode('.',$ids);
    $prior=$memory[$group]??null;
    if(($prior['side']??null)==='A')return $answer($report.' You preferred the original balance for these stems. Ask to show mix preferences to forget that choice.');
    $amount=max(.5,min(3,max($a['peak']+3,$a['lufs']+14)));
    $moves=[];$lines=[];
    foreach($levels as $id=>$level){
        $old=(float)$rows[$id]['trim'];
        $next=max($old-3,round(max(-12,$old-$amount*(1-($highest-$level)/30)),1));
        if($prior)$next=max(-12,$old-3,(float)$prior['settings'][$id]);
        if($next>=$old-.01)continue;
        $moves[]=['id'=>$id,'before'=>$old,'after'=>$next];
        $lines[]=mb_substr((string)$names[$id],0,60)." · $old → $next dB";
    }
    if(count($moves)!==count($levels))return $answer($report.' Some saved trims are already reached. No additional group cut proposed.');
    $why=$prior?'Reusing your approved combination within 3 dB per stem.':'Try reducing the strongest active stems together for more headroom. The post-insert levels are measured before the buses.';
    $plan=['kind'=>'whole','a'=>$a,'moves'=>$moves,'labels'=>$lines,'group'=>$group,'mix_revision'=>stem_whole_revision($state),
        'learned_from'=>$prior?[$prior['history_id'],$prior['version']]:null];
    return $answer($report."\n".$why."\n".implode("\n",$lines),$plan);
}

function stem_whole_verified(array $binding,array $changes): bool
{
    $plan=$binding['preview_source']??[];
    if(($plan['kind']??'')!=='whole'||empty($binding['event_id'])||$binding['outcome']!=='success'
        ||count($binding['commands'])!==1||$binding['commands'][0]['type']!=='whole_trim'
        ||($binding['observations'][0]['verified']??false)!==true||($binding['observations'][0]['status']??'')!=='success')return false;
    $expected=[];
    foreach($plan['moves'] as $move)$expected['stems.'.$move['id'].'.trim']=$move;
    foreach($changes as $change){
        $path=$change['path']??'';
        if(in_array($path,['playhead','playing','selectedStemId'],true))continue;
        $move=$expected[$path]??null;
        if(!$move||!is_numeric($change['before']??null)||!is_numeric($change['after']??null)
            ||abs($move['before']-$change['before'])>.00001||abs($move['after']-$change['after'])>.00001)return false;
        unset($expected[$path]);
    }
    return !$expected&&count($plan['moves'])>=(isset($plan['refinement'])?1:2);
}

function stem_whole_review(array $plan,string $side): array
{
    return ['side'=>$side,'group'=>$plan['group'],'settings'=>array_column($plan['moves'],$side==='A'?'before':'after','id'),
        'a'=>$plan['a'],'b'=>$plan['b'],'goal'=>$plan['refinement']['title']??null];
}
