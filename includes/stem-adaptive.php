<?php
declare(strict_types=1);

// The preview and feedback records stay attached to the existing private
// inspection. A strategy refines a measured marker, never a free-form prompt.
const STEM_STRATEGIES = [
    'peak'=>'High peaks', 'clip'=>'Clipping', 'balance'=>'Stereo balance',
    'eq1'=>'EQ at 80 Hz', 'eq2'=>'EQ at 250 Hz', 'eq3'=>'EQ at 1 kHz',
    'eq4'=>'EQ at 4 kHz', 'eq5'=>'EQ at 12 kHz', 'compression'=>'Compression',
    'space3'=>'Vocal space at 1 kHz', 'space4'=>'Vocal space at 4 kHz',
];

function stem_strategy_target(PDO $pdo,array $ctx,array $target,array $row,array $input): array
{
    $code=$input['strategy']??'';
    if($code==='')return $target;
    if(!is_string($code)||$target['source']!=='stem'||!in_array($target['issue'],['peak','clip'],true)
        ||!isset(STEM_STRATEGIES[$code])||in_array($code,['peak','clip','balance'],true))stem_correction_bad();
    $m=json_decode($row['metrics_json'],true,6,JSON_THROW_ON_ERROR);
    if($m['peak']===null||$m['peak'] < -50)stem_correction_bad();
    if($code==='compression'){
        if($m['crest']<12||$m['peak'] < -34||$m['peak']>0)stem_correction_bad();
        $target['base']=min(50,20+(int)round(($m['crest']-12)*2));
        $target['min']=10;$target['max']=60;
    }else{
        $band=(int)substr($code,-1)-1;
        $power=$m['bands'][$band];
        if(str_starts_with($code,'space')){
            $vocal=$input['vocal']??null;
            if(!is_string($vocal)||!isset($ctx['keys'][$vocal])||$vocal===$target['key']||$power<20
                ||in_array($target['role'],['Vocal','Vocals'],true))stem_correction_bad();
            $other=stem_soundbase_query($pdo,"SELECT s.metrics_json,p.evidence_json FROM stem_inspection_sources s
                JOIN stem_inspection_events p ON p.run_id=s.run_id AND p.source_key=s.source_key
                WHERE s.run_id=? AND s.source_key=? AND s.source_kind='stem' AND p.phase=4 AND p.actor_user_id=?",
                [$target['run'],$vocal,$ctx['scope'][0]])->fetch(PDO::FETCH_ASSOC);
            if(!$other)stem_correction_bad();
            $role=json_decode($other['evidence_json'],true,8,JSON_THROW_ON_ERROR)['source']['role']??'';
            $voice=json_decode($other['metrics_json'],true,6,JSON_THROW_ON_ERROR);
            if(!in_array($role,['Vocal','Vocals'],true)||$voice['bands'][$band]<20||$voice['peak']===null||$voice['peak'] < -50)
                stem_correction_bad();
            $target['vocal']=$vocal;
            $target['base']=15;
        }else{
            if($power<45||$power<max($m['bands']))stem_correction_bad();
            $target['base']=min(25,10+(int)round(($power-45)/4));
        }
        $target['min']=5;$target['max']=30;
    }
    $target['issue']=$code;
    return $target;
}

// Only identical passage/mode comparisons with distinct candidate settings
// qualify. Never accept a client-supplied win count, rate or preference weight.
function stem_trial(mixed $raw,array $proposal,string $choice,int $amount,array $after): array
{
    if(!is_array($raw)||!is_bool($raw['blind']??null)||!$proposal['count']||$proposal['amount']===$proposal['base'])
        stem_correction_bad();
    $standard=stem_correction_reading($raw['standard']??null);
    $personal=stem_correction_reading($raw['personal']??null);
    $winner=match($choice){'accept'=>'personal','adjust'=>'standard','reject'=>'original'};
    $standardWon=$winner==='standard';
    if($amount!==($standardWon?$proposal['base']:$proposal['amount'])
        ||$after!==($standardWon?$standard:$personal))stem_correction_bad();
    return compact('standard','personal','winner')+['blind'=>$raw['blind']];
}

function stem_revision_delta(array $a,array $b): array
{
    $result=[];
    foreach(['fullScale','peak','lufs','rightPct','correlation','crest','quietPct'] as $field){
        $from=$a[$field];$to=$b[$field];
        $delta=$from===null||$to===null?null:round($to-$from,2);
        // Only score technical targets. A louder mix or a narrower image
        // does not establish a better production.
        $direction='measured';
        if($delta===null)$direction='unavailable';
        elseif($delta==0)$direction='unchanged';
        elseif($field==='fullScale')$direction=$delta<0?'improved':'worse';
        elseif($field==='peak'&&max($from,$to)>-1)$direction=$delta<0?'improved':'worse';
        $result[$field]=compact('from','to','delta','direction');
    }
    return $result;
}

function stem_revisions(PDO $pdo,array $ctx,array $input): array
{
    $a=$input['first']??'';$b=$input['second']??'';
    foreach([$a,$b] as $id)if(!is_string($id)||!preg_match('/\A[a-f0-9]{64}\z/',$id))stem_correction_bad();
    if($a===$b)throw new DomainException('Choose two different reports.',422);
    $rows=stem_soundbase_query($pdo,"SELECT r.run_id,r.media_revision,r.skipped,r.created_at,s.source_key,
        s.fingerprint,s.metrics_json FROM stem_inspection_runs r JOIN stem_inspection_sources s ON r.run_id=s.run_id
        WHERE r.user_id=? AND r.workspace_id=? AND r.track_id=? AND r.run_id IN (?,?) ORDER BY s.source_key",
        [...$ctx['scope'],$a,$b]);
    $sources=[];$info=[];
    while($row=$rows->fetch(PDO::FETCH_ASSOC)){
        $id=$row['run_id'];
        $info[$id]=['at'=>(int)$row['created_at'],'skipped'=>(int)$row['skipped'],'revision'=>$row['media_revision']];
        $sources[$id][$row['source_key']]=$row;
    }
    if(!isset($info[$a],$info[$b]))throw new DomainException('One of these reports is unavailable.',404);
    $sameMedia=$info[$a]['revision']===$info[$b]['revision'];
    $items=[];
    foreach(array_keys($sources[$a]+$sources[$b]) as $key){
        $left=$sources[$a][$key]??null;$right=$sources[$b][$key]??null;
        if(!$left||!$right){
            $items[]=['key'=>$key,'state'=>$left?'first only':'second only'];
            continue;
        }
        $x=json_decode($left['metrics_json'],true,6,JSON_THROW_ON_ERROR);
        $y=json_decode($right['metrics_json'],true,6,JSON_THROW_ON_ERROR);
        $same=$left['fingerprint']===$right['fingerprint'];
        $compatible=$x['channels']===$y['channels']&&abs($x['duration']-$y['duration'])<=100;
        $item=['key'=>$key,'state'=>!$compatible?'different length or channels':
            ($key==='mix'?($same?'same settings':'changed settings'):($same?'same file':'different file')),
            'durations'=>[$x['duration'],$y['duration']]];
        if($compatible)$item['metrics']=stem_revision_delta($x,$y);
        $items[]=$item;
    }
    return ['items'=>$items,'sameMedia'=>$sameMedia,'skipped'=>[$info[$a]['skipped'],$info[$b]['skipped']],
        'times'=>[$info[$a]['at'],$info[$b]['at']]];
}
