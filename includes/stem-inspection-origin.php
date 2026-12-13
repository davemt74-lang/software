<?php
declare(strict_types=1);

// Private, owner-submitted measurements. These are never verified authorship,
// a provider receipt, a training grant, or an instruction to modify a recording.
function stem_inspection_origin(mixed $raw,int $duration): array
{
    $bad=static function(): never {throw new DomainException('Invalid origin check. Inspect the recording again.',422);};
    if(!is_array($raw)||($raw['model']??null)!=='vp3-fp1'||!is_array($raw['sections']??null)
        ||!array_is_list($raw['sections']))$bad();
    $reading=static function(array $row,bool $isSource)use($bad): array{
        $reason=$row['reason']??null;
        if(!array_key_exists('score',$row))$bad();
        $score=$row['score'];
        if($reason==='ok'){
            if(!is_int($score)||$score<0||$score>1000)$bad();
        }elseif($score!==null||(!in_array($reason,['quiet','sparse','narrow','steady'],true)
            &&!($isSource&&in_array($reason,['short','unavailable'],true))))$bad();
        return ['score'=>$score,'reason'=>$reason];
    };
    $total=$reading($raw,true);
    $parts=[];
    $count=$total['reason']==='unavailable'||$duration<10000?0:max(1,intdiv($duration,15000));
    if(count($raw['sections'])!==$count||($total['reason']!=='unavailable'&&($total['reason']==='short')!==($duration<10000)))$bad();
    foreach($raw['sections'] as $i=>$section){
        $from=intdiv($duration*$i,$count);
        $to=intdiv($duration*($i+1),$count);
        if(!is_array($section)||($section['from']??null)!==$from||($section['to']??null)!==$to)$bad();
        $part=$reading($section,false);
        if($count===1&&$total!==$part)$bad();
        $parts[]=['from'=>$from,'to'=>$to]+$part;
    }
    return ['model'=>'vp3-fp1']+$total+['sections'=>$parts];
}

// The server owns the event identity, actor, phase and source relationship.
// Findings are derived from the bounded scores. No client-provided labels, links,
// passages of audio or free-form evidence are carried through.
function stem_inspection_record_origin(PDO $pdo,string $run,string $key,int $actor,int $time,array $origin): void
{
    stem_soundbase_query($pdo,"INSERT INTO stem_inspection_events
        (event_id,run_id,source_key,phase,kind,schema_version,actor_user_id,created_at,evidence_json)
        VALUES(?,?,?,3,'origin_signal',1,?,?,?)",[
            hash('sha256',"origin-v1/$run/$key"),$run,$key,$actor,$time,json_encode($origin,JSON_THROW_ON_ERROR)
        ]);
}

function stem_inspection_load_origins(PDO $pdo,string $id,int $actor,array &$sources): void
{
    $rows=stem_soundbase_query($pdo,"SELECT source_key,evidence_json FROM stem_inspection_events
        WHERE run_id=? AND phase=3 AND kind='origin_signal' AND schema_version=1 AND actor_user_id=?
        AND marker_no IS NULL AND asset_id IS NULL AND parent_event IS NULL",[$id,$actor]);
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        $key=$row['source_key'];
        if(!isset($sources[$key])||isset($sources[$key]['origin']))throw new DomainException('Ambiguous origin evidence.',409);
        $raw=json_decode($row['evidence_json'],true,6,JSON_THROW_ON_ERROR);
        $sources[$key]['origin']=stem_inspection_origin($raw,$sources[$key]['duration']);
    }
    foreach($sources as $s){
        if(!isset($s['origin']))throw new DomainException('Incomplete origin report. Inspect the recording again.',409);
    }
}
