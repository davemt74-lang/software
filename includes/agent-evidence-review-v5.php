<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-journal-v3.php';

/** Terms can suggest a connection. They never establish identity or a promise. Restrict
 * comparisons to concrete labels in one complete source passage, never joined fragments.
 */
function vp3_review_terms_v5(string $line):array
{
    if(mb_strlen($line)>800||preg_match('/\b(?:not|never|maybe|possibly|cancelled|canceled|instead|if|unless|tentative)\b|\?/iu',$line))return [];
    $fields=[];
    if(preg_match_all('/\b(?:deadline(?: is|:)?|due(?: by| on)?|must be paid by)\s+((?:mon|tues|wednes|thurs|fri|satur|sun)day|20\d\d-\d\d-\d\d)\b/iu',$line,$m)===1){
        $value=strtolower($m[1][0]);
        if(!is_numeric($value[0])||checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4)))$fields['deadline']=$value;
    }
    if(preg_match_all('/\broom\s+([a-z]|\d{1,4}[a-z]?)\b/iu',$line,$m)===1)$fields['room']=strtoupper($m[1][0]);
    if(preg_match('/\b(?:another|the other|a different) room\b/iu',$line))$fields['room']='unspecified';
    return $fields;
}

function vp3_review_subject_v5(string $label):array
{
    $parts=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower($label),-1,PREG_SPLIT_NO_EMPTY);
    return array_values(array_filter(array_unique($parts),static fn($term)=>mb_strlen($term)>=4
        &&!in_array($term,['research','excerpts','review','recording','meeting','deposit','deadline','schedule',
            'room','this','that','what','when','were','with','from','have','will','does','about','their','details'],true)));
}

/** Compare only windows on the same authorized calendar. A saved window is neither a
 * booking nor confirmation of venue availability. Never move a second hold.
 */
function vp3_review_windows_v5(array $evidence,array $topic,int $now):array
{
    $possible=[];$conflicts=[];
    foreach($evidence as $ref=>$event){
        if(($event['kind']??'')!=='calendar'||empty($event['review_window']))continue;
        $window=$event['review_window'];
        if(empty($window['start_at_utc'])||empty($window['end_at_utc']))continue;
        $start=strtotime($window['start_at_utc'].' UTC');$end=strtotime($window['end_at_utc'].' UTC');
        if(!$start||!$end||$end<=$now||$end<=$start)continue;
        $conflicts[$ref]=[$start,$end];
        if(count(array_intersect($topic,vp3_review_subject_v5($event['title'])))<2)continue;
        if($start<=$now||$end-$start<3600||!empty($window['all_day'])||!empty($window['content_truncated']))continue;
        $possible[$ref]=$start;
    }
    asort($possible);
    foreach($possible as $ref=>$start){
        foreach($conflicts as $other=>[$a,$b])if($other!==$ref&&$a<$start+3600&&$b>$start)continue 2;
        return ['candidate'=>$ref,'start_utc'=>gmdate(DATE_ATOM,$start),'minutes'=>60,
            'status'=>'conditional','requires'=>'Check current room, complete calendar, preparation time and venue availability before proposing this hour.'];
    }
    return ['status'=>'gap','requires'=>'Recheck current availability for an uninterrupted hour.'];
}

/** Compare native receipts inside the bound private assessment only. Original words,
 * speaker names and meeting contents stay in their authorized stores. A revised or
 * revoked recording cannot be reconstructed from a quote, a note or a prior plan.
 */
function vp3_evidence_review_v5(PDO $db,array $user,array $binding,array $evidence):array
{
    $pages=[];$recordings=[];
    foreach($evidence as $ref=>$row){
        if(($row['ref']??'')!==$ref||!preg_match('/^[a-f0-9]{64}$/D',$row['revision']??''))continue;
        if(($row['kind']??'')==='specialist_result'&&($row['specialist']??'')==='research'
            &&($row['artifact']['artifact_type']??'')==='public_research_excerpts'
            &&preg_match('/^specialist-result:[1-9]\d*$/D',$ref))$pages[$ref]=$row;
        if(($row['kind']??'')==='transcript'&&preg_match('/^transcript:[1-9]\d*$/D',$ref))$recordings[$ref]=$row;
    }
    if(!$pages||!$recordings)return [];
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    require_once __DIR__.'/agent-initiative-transcripts-v1.php';
    $access=vp3_specialist_cycle_access_v1($db,$user);
    $active=static fn(string $role):bool=>!empty($access[$role]['allowed'])&&$access[$role]['activity_mode']==='proactive';
    if(!$active('research')||!$active('transcripts'))return [];
    require_once __DIR__.'/agent-initiative-result-evidence-v1.php';
    $coverage=[];
    $livePages=vp3_initiative_result_evidence_v1($db,$user,$binding,new DateTimeImmutable(),array_keys($pages),$coverage);
    $snapshots=[];$output=[];
    foreach($livePages as $ref=>$page){
        if(($pages[$ref]['revision']??null)!==$page['revision'])continue;
        $parent=$page['parent_source'];
        $fromSession=preg_match('/^transcript-research:(\d+):[a-f0-9]{64}$/D',$parent,$origin);
        $task=preg_match('/^task-research:(\d+)$/D',$parent,$ownerTask);
        if($task&&!$active('tasks'))continue;
        $topic=vp3_review_subject_v5($page['title']);
        $matches=[];
        foreach($recordings as $key=>$recording){
            if($fromSession?$key==='transcript:'.$origin[1]:
                count(array_intersect($topic,vp3_review_subject_v5($recording['title'])))>=2)$matches[$key]=$recording;
        }
        if(count($matches)!==1)continue;
        $key=array_key_first($matches);
        $facts=[];
        foreach($page['artifact']['facts'] as $i=>$fact){
            if(empty($fact['source_url'])||empty($fact['quote']))continue;
            $terms=vp3_review_terms_v5($fact['quote']);
            if($terms)$facts[$i]=[$terms,$fact];
        }
        if(!$facts)continue;
        if(!isset($snapshots[$key])){
            if(count($snapshots)>=2)continue;
            try{
                $scope=vp3_initiative_transcript_capabilities_scope_v1($db,vp3_initiative_tools_scope_v1($db,$user,$binding),$binding);
                $snapshot=vp3_initiative_transcript_capabilities_snapshot_v1($db,$scope,(int)substr($key,11));
            }catch(PDOException $error){throw $error;}
            catch(RuntimeException $error){
                if(!in_array($error->getCode(),[403,404,409,503],true))throw $error;
                continue;
            }
            if($snapshot['revision']!==$recordings[$key]['revision'])continue;
            $snapshots[$key]=vp3_transcript_evidence_v1($snapshot['map'],'discuss','room deposit deadline due',0,6000);
        }
        foreach($snapshots[$key]['segments'] as $segment){
            if($segment['kind']!=='transcript'||$segment['partial'])continue;
            $spoken=vp3_review_terms_v5($segment['text']);
            if(!$spoken)continue;
            foreach($facts as $index=>[$terms,$fact]){
                $differences=[];
                foreach(array_intersect_key($spoken,$terms) as $field=>$value){
                    if($value===$terms[$field])continue;
                    if($field==='deadline'&&is_numeric($value[0])!==is_numeric($terms[$field][0]))continue;
                    $differences[$field]=['written'=>$terms[$field],'spoken'=>$value];
                }
                if(!$differences)continue;
                $digest=vp3_role_hash_v3([$ref,$key,$differences]);
                if(isset($output[$digest]))continue;
                $decision=['state'=>'possible_conflict','differences'=>$differences,
                    'written'=>['ref'=>$ref,'revision'=>$page['revision'],'passage'=>$index,'checked_at'=>$page['artifact']['checked_at'],
                        'date_of_publication'=>'unknown','origin'=>'public_excerpt'],
                    'spoken'=>['ref'=>$key,'revision'=>$recordings[$key]['revision'],'segment'=>$segment['id'],
                        'attribution'=>$segment['attribution'],'confidence'=>$segment['confidence'],'start_ms'=>$segment['started_ms'],'end_ms'=>$segment['ended_ms'],
                        'correction_revision'=>$segment['correction_revision'],'coverage'=>$snapshots[$key]['complete']?'full':'partial'],
                    'limits'=>'A possible match proves neither an agreement nor independent confirmation. No promise, payment, booking or outreach is authorized.',
                    'next_check'=>'Compare the original terms with the speaker, room, date and applicable version.',
                    'private_option'=>'Keep the current commitment unchanged. Compare an alternative that needs no early payment or new reservation.'];
                if($task)$decision['owner_task']='task:'.$ownerTask[1];
                if(isset($differences['room'])){
                    if($active('planning'))$decision['planning']=vp3_review_windows_v5($evidence,$topic,time());
                    if($active('brainstorm'))$decision['private_alternatives']=[
                        ['option'=>'Keep the start with advance preparation','gain'=>'Preserve the full hour.',
                            'compare'=>'Check the written setup terms.','reject_if'=>'Advance setup is unconfirmed.'],
                        ['option'=>'Start later with an extension','gain'=>'Recover the time needed for setup.',
                            'compare'=>'Compare the hold end with the next calendar commitment.','reject_if'=>'A full hour or an extension is unavailable.'],
                        ['option'=>'Check another date','gain'=>'Avoid relying on disputed terms.',
                            'compare'=>'Check current holds and the payment deadline.','reject_if'=>'No suitable opening remains before the deadline.'],
                    ];
                }
                if($active('curiosity')&&$task){
                    // Only a uniquely matching, confirmed owner reply can retire a field.
                    // Even that never changes the evidence or grants authority to act.
                    $missing=$differences;$answers=[];
                    foreach($evidence as $answerRef=>$answer){
                        if(($answer['kind']??'')!=='curiosity_finding'||!preg_match('/^curiosity-finding:[a-f0-9]{32}$/D',$answerRef)
                            ||($answer['ref']??null)!==$answerRef||!preg_match('/^[a-f0-9]{64}$/D',$answer['revision']??'')
                            ||count(array_intersect($topic,vp3_review_subject_v5($answer['detail'])))<2)continue;
                        foreach(array_intersect_key(vp3_review_terms_v5($answer['detail']),$differences) as $field=>$value){
                            if($value!=='unspecified')$answers[$field][$value]=$answerRef;
                        }
                    }
                    foreach($answers as $field=>$values){
                        if(count($values)!==1)continue;
                        $decision['owner_clarification'][$field]=reset($values);
                        unset($missing[$field]);
                    }
                    if($missing)$decision['question']=isset($missing['room'])?'Which room does the offer cover?':'Which deadline applies to this commitment?';
                }
                $output[$digest]=$decision;
                if(count($output)>=2)return array_values($output);
            }
        }
    }
    return array_values($output);
}

/** A disagreement can inform private reasoning, never an automatic assignment,
 * posted finding or announcement. Unrelated assignments retain their own authority.
 */
function vp3_review_eligible_v5(array $reviews,array $row):bool
{
    $refs=array_merge($row['refs']??[],[$row['primary']??'']);
    foreach($reviews as $review){
        $blocked=[$review['written']['ref'],$review['spoken']['ref']];
        if(isset($review['owner_task'])){
            $blocked[]=$review['owner_task'];
            $blocked[]='task-research:'.substr($review['owner_task'],5);
            $blocked[]='specialist:office:'.$review['owner_task'];
        }
        if(isset($review['planning']['candidate']))$blocked[]=$review['planning']['candidate'];
        if(array_intersect($refs,$blocked))return false;
    }
    return true;
}
