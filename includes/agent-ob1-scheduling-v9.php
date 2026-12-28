<?php
declare(strict_types=1);

// Keep the scheduled review and one independent catch-up in flight. Explicit
// selections, specialist discovery and assignment leases keep their own gates.
const VP3_OB1_PARALLEL_V9=2;
const VP3_OB1_REPORTS_V9=8;

/** A timestamp must come from an authorized native record, never model output.
 * Catch-up resolves local dates in the owner's time zone. Calendar occurrences
 * and meeting prep already carry UTC starts. A date alone is not a time. */
function vp3_ob1_deadline_v9(array $evidence,int $now,array $reports=[]):int
{
    $earliest=PHP_INT_MAX;
    $keep=static function(int $at)use(&$earliest,$now):void{
        if($at>$now&&$at<=$now+86400)$earliest=min($earliest,$at);
    };
    foreach($evidence as $record){
        if(empty($record['revision'])||($record['priority']??null)==='low')continue;
        if(isset($record['deadline_epoch'])&&is_int($record['deadline_epoch']))$keep($record['deadline_epoch']);
        if(!empty($record['review_window']['all_day']))continue;
        $start=$record['review_window']['start_at_utc']??$record['meeting_prep']['starts_at']??null;
        if(is_string($start)&&strlen($start)>10)$keep(vp3_catch_up_timestamp_v1($start,new DateTimeZone('UTC'))??0);
    }
    foreach($reports as $item){
        require_once __DIR__.'/agent-report-attention-v8.php';
        [$choice,$deadline]=vp3_attention_facts_v8($item);
        if($choice&&!empty($item['source_revision']))$keep($deadline);
    }
    return $earliest===PHP_INT_MAX?0:$earliest;
}

/** Native, revision-bound comparisons only. The scheduler already owns an
 * authorized snapshot. Never match labels, free text or the same projection.
 * Limit the search to the current batch against the remaining inbox. */
function vp3_ob1_report_partners_v11(array $batch,array $candidates,array $native):array
{
    if(!$batch||!$candidates)return [];
    require_once __DIR__.'/agent-review-peers-v8.php';
    $seen=$links=[];
    foreach($batch as $key){
        $a=$native[$key];
        if(($a['state']??null)!=='ready'||empty($a['source_revision']))continue;
        $to=vp3_role_report_id_v3($a);
        $origin=vp3_peer_origins_v8('@report:1',$a);
        if(!$origin)continue;
        foreach($candidates as $other){
            if(isset($seen[$other])||!isset($native[$other]))continue;
            $b=$native[$other];
            $from=vp3_role_report_id_v3($b);
            if($from===$to||($b['state']??null)!=='ready'||empty($b['source_revision']))continue;
            if(vp3_peer_relation_v8($to,$from,$a,$b)==='unlinked'
                &&vp3_peer_relation_v8($from,$to,$b,$a)==='unlinked')continue;
            $proof=vp3_peer_origins_v8('@report:2',$b);
            if(!$proof||array_intersect($origin,$proof))continue;
            $seen[$other]=true;
            $links[$key]=$other;
            if(count($links)>=VP3_PEER_LIMIT_V8)return $links;
            break;
        }
    }
    return $links;
}

/** Preserve the existing urgent choice and oldest unread receipt. Fill the
 * extra places with different specialists before taking repeat reports. */
function vp3_ob1_report_batch_v9(array $keys,array $native):array
{
    $seen=[];$first=[];$more=[];$bytes=0;
    foreach($keys as $key){
        if(!isset($native[$key]))continue;
        $role=vp3_role_report_id_v3($native[$key]);
        if(count($first)<2||!isset($seen[$role]))$first[]=$key;
        else $more[]=$key;
        $seen[$role]=true;
    }
    $batch=[];
    foreach([...$first,...$more] as $key){
        if(count($batch)>=VP3_OB1_REPORTS_V9||(count($batch)>=2&&$bytes>=24000))break;
        // A large report keeps its place in the inbox. It must not exclude
        // smaller independent observations that still fit in this assessment.
        $size=strlen(json_encode($native[$key],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        if(count($batch)>=2&&$bytes+$size>24000)continue;
        $bytes+=$size;
        $batch[]=$key;
    }
    // Pull an exact partner into the same assessment when possible.
    // Never replace the first two, a previously linked report, or the anchor.
    // A displaced tail remains unacknowledged and keeps its inbox age.
    $links=vp3_ob1_report_partners_v11($batch,array_diff($keys,$batch),$native);
    $protected=array_fill_keys([...array_slice($batch,0,2),...array_keys($links)],true);
    foreach($links as $anchor=>$partner){
        $size=strlen(json_encode($native[$partner],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        foreach(array_reverse($batch,true) as $index=>$key){
            if(isset($protected[$key]))continue;
            $before=strlen(json_encode($native[$key],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            if($bytes-$before+$size>24000)continue;
            $batch[$index]=$partner;
            $protected[$partner]=true;
            $bytes+=$size-$before;
            break;
        }
    }
    return $batch;
}

/** Partition the inbox by immutable work identity, under the owner lock.
 * The earlier assessment can read all queued receipts for each of its roles.
 * A legacy assessment can take any native report, so leave it those receipts.
 * No queued row is edited, acknowledged or re-leased by this operation. */
function vp3_ob1_disjoint_v9(array $pending,array &$keys,?array &$cycle):void
{
    foreach($pending as $goal){
        $occupied=$goal['ob1_reports_v9']??(isset($goal['report_only'])?[$goal['report_only']]:null);
        $keys=is_array($occupied)?array_values(array_diff($keys,array_filter($occupied,'is_string'))):[];
        if($cycle!==null&&is_array($goal['idle_specialist_reviews']??null))
            $cycle['due']=array_values(array_diff($cycle['due'],array_filter($goal['idle_specialist_reviews'],'is_string')));
    }
}

function vp3_ob1_fresh_sources_v9(array $evidence,array $pending):array
{
    foreach($pending as $goal)foreach($evidence as $ref=>$row){
        $known=$goal['sources'][$ref]??null;
        if($known===null)continue;
        if($known===$row['revision']||($goal['canonical_sources'][$ref]??$known)===($row['canonical_source_revision']??$row['revision']))
            unset($evidence[$ref]);
    }
    return $evidence;
}
