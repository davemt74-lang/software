<?php
declare(strict_types=1);

require_once __DIR__.'/agent-ob1-strategy-v13.php';

/** Scope and objective survive a paraphrase, never source authority. */
function vp3_leadership_digest_v14(array $values):string
{
    return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
}

function vp3_leadership_objective_v14(array $job):string
{
    return vp3_leadership_digest_v14([$job['tool'],$job['primary'],
        vp3_idea_intent_v8($job['objective']??$job['focus']??'')['key']]);
}

/** Calendar dates and all-day entries carry no inferred time. Unlike dispatch
 * priority, the historical index retains a deadline after it has elapsed. */
function vp3_leadership_deadline_v14(array $item):int
{
    if(empty($item['revision'])||!empty($item['review_window']['all_day']))return 0;
    $at=$item['deadline_epoch']??null;
    if(is_int($at)&&$at>0&&$at<=99999999999)return $at;
    $start=$item['review_window']['start_at_utc']??$item['meeting_prep']['starts_at']??null;
    return is_string($start)&&strlen($start)>10?max(0,vp3_catch_up_timestamp_v1($start,new DateTimeZone('UTC'))??0):0;
}

/** Private, ephemeral stage keys. Never serialize these references. */
function vp3_leadership_transmission_v14(array $before,array $after):array
{
    $picks=static function(array $packet):array{
        $s=$packet['review_contract']['next_steps']??[];
        return array_fill_keys([...array_values($s['consider_by_source_role']??[]),...($s['additional_obligations']??[])],true);
    };
    return ['shortlist'=>$picks($before),'sent'=>$picks($after),
        'facts'=>array_fill_keys(array_column($after['evidence']??[],'ref'),true),
        'contract'=>isset($after['review_contract']['roles'])];
}

function vp3_leadership_risk_v14(int $deadline,int $now,int $next):string
{
    return match(true){
        $deadline===0=>'undated',$deadline<=$now=>'elapsed',$next<=$now=>'unknown',
        $next>=$deadline=>'at_risk',default=>'before_deadline',
    };
}

/** Derive options from validated actions. A provider's prose alone cannot
 * record a choice, an alternative, or an admission. */
function vp3_leadership_receipt_v14(array $scope,array $evidence,array $trace,array $proposed,array $ideas,
    array $checks,array $holds,array $admitted,int $now,int $next,array $progress=[]):array
{
    $intent=[];$covered=[];
    foreach([...$proposed,...$ideas] as $job){
        $objective=vp3_leadership_objective_v14($job);
        $intent[$objective]??=$job;
        $covered[$job['primary']]=true;
    }
    $unhandled=[];
    foreach($evidence as $ref=>$item){
        if(isset($covered[$ref]))continue;
        $at=vp3_leadership_deadline_v14($item);
        $paid=($item['specialist']??'')==='connected-sites'&&($item['status']??'')==='open'
            &&in_array($item['site_kind']??'',['vinyl_blocked','playback','health','commerce_review'],true);
        if(!$paid&&!$at&&!isset($trace['transport']['shortlist'][$ref]))continue;
        $unhandled[$ref]=[$at&&$at<=$now+600?0:($paid?1:2),$at?:PHP_INT_MAX];
    }
    asort($unhandled);
    foreach($unhandled as $ref=>$_){
        $intent[vp3_leadership_digest_v14(['review',$ref])]=['primary'=>$ref,'refs'=>[$ref]];
    }
    $transport=$trace['transport']??[];
    $cases=[];
    foreach(array_slice($intent,0,32,true) as $objective=>$job){
        $ref=$job['primary'];$versions=[];$deadline=0;
        foreach($job['refs'] as $source){
            $versions[$source]=$evidence[$source]['revision']??null;
            $at=vp3_leadership_deadline_v14($evidence[$source]??[]);
            if($at&&(!$deadline||$at<$deadline))$deadline=$at;
        }
        ksort($versions);
        $case=vp3_leadership_digest_v14([$scope,$ref,$objective]);
        $version=vp3_leadership_digest_v14([$case,$versions]);
        $risk=vp3_leadership_risk_v14($deadline,$now,$next);
        $fact=isset($transport['facts'][$ref]);
        $shortlisted=isset($transport['shortlist'][$ref]);
        $sent=isset($transport['sent'][$ref]);
        $proposedAction=isset($job['tool']);
        $status=$admitted[$objective]??null;
        $restriction=vp3_review_dependency_v10($job,$checks,$holds);
        $reason=match(true){
            $status==='queued'=>'accepted',$status==='existing'=>'already_queued',
            in_array(null,$versions,true)=>'source_changed',$restriction!==null=>'verify_evidence',
            !$fact=>'evidence_omitted',$shortlisted&&!$sent=>'guidance_omitted',
            !$proposedAction&&!$shortlisted=>'outside_shortlist',!$proposedAction=>'no_proposal',
            default=>'not_admitted',
        };
        [$decision,$alternative,$trigger]=match($reason){
            'accepted'=>['prepare',$risk==='before_deadline'?'wait':'none','child_receipt'],
            'already_queued'=>['monitor','none','child_receipt'],
            'source_changed','verify_evidence'=>['hold','none','changed_evidence'],
            default=>['defer','none','next_review'],
        };
        if($decision==='defer'&&$fact&&$sent&&$risk==='before_deadline')$alternative='wait';
        if($decision==='hold'&&$restriction==='verify')$alternative='verify';
        foreach($checks as $review){
            if(($review['source']??null)!==$ref||($review['inspection']['gap']??null)!=='none')continue;
            if(($review['alternative']??'')==='verify'&&$decision==='prepare')$alternative='verify';
        }
        $id=vp3_leadership_digest_v14([$version,$reason,$decision]);
        $cases[]=compact('id','case','version','decision','alternative','trigger','reason','deadline','risk','fact','shortlisted','sent','proposedAction');
    }
    $verified=$unanswered=0;
    foreach($trace['offers']??[] as $role=>$offer){
        if(empty($offer['peer_transmitted']))continue;
        if(!empty($offer['peer_replied'])&&!empty($checks[$role]['peer']))++$verified;
        else ++$unanswered;
    }
    $suppliers=$trace['suppliers']??[];
    return ['format'=>14,'at'=>$now,'next'=>$next,'cases'=>$cases,'overflow'=>count($intent)-count($cases),'suppliers'=>$suppliers,
        'verified'=>$verified,'unanswered'=>$unanswered,'progress'=>$progress];
}

/** Exact private schema. Unknown future formats stay unreadable, never
 * projected as a deliberate choice to wait. */
function vp3_leadership_safe_v14(mixed $row):?array
{
    if(!is_array($row)||count($row)!==9||($row['format']??null)!==14
        ||!is_array($row['cases']??null)||!array_is_list($row['cases'])||count($row['cases'])>32
        ||!is_array($row['progress']??null)||count($row['progress'])>66)return null;
    if(!is_array($row['suppliers']??null))return null;
    foreach($row['suppliers'] as $role=>$status){
        if(!in_array($role,['production','planning','hardware','commerce','transcripts'],true)
            ||!is_array($status)||count($status)!==4||!in_array($status['state']??null,
                ['not_checked','not_supplied','restricted','expired','unmatched','available'],true))return null;
        foreach(['received','observed','count'] as $k)
            if(!is_int($status[$k]??null)||$status[$k]<0||$status[$k]>99999999999)return null;
    }
    foreach(['at','next','overflow','verified','unanswered'] as $k)
        if(!is_int($row[$k]??null)||$row[$k]<0||$row[$k]>99999999999)return null;
    if($row['verified']+$row['unanswered']>2)return null;
    foreach($row['progress'] as $k=>$v){
        $cursor=in_array($k,['ideas','parents'],true);
        if(!is_string($k)||(!$cursor&&!preg_match('/^[a-f0-9]{64}$/D',$k))
            ||!((is_int($v)&&$v>=0)||(!$cursor&&is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v))))return null;
    }
    $seen=[];
    foreach($row['cases'] as $c){
        if(!is_array($c)||count($c)!==13)return null;
        foreach(['id','case','version'] as $k)
            if(!is_string($c[$k]??null)||!preg_match('/^[a-f0-9]{64}$/D',$c[$k]))return null;
        if(isset($seen[$c['id']]))return null;
        $seen[$c['id']]=true;
        foreach(['fact','shortlisted','sent','proposedAction'] as $k)if(!is_bool($c[$k]??null))return null;
        if(!is_int($c['deadline']??null)||$c['deadline']<0||$c['deadline']>99999999999
            ||($c['risk']??null)!==vp3_leadership_risk_v14($c['deadline'],$row['at'],$row['next']))return null;
        foreach(['decision'=>['prepare','monitor','hold','defer'],'alternative'=>['none','wait','verify'],
            'trigger'=>['child_receipt','changed_evidence','next_review'],
            'reason'=>['accepted','already_queued','source_changed','verify_evidence','evidence_omitted',
                'guidance_omitted','outside_shortlist','no_proposal','not_admitted']] as $k=>$codes)
            if(!in_array($c[$k]??null,$codes,true))return null;
        if($c['id']!==vp3_leadership_digest_v14([$c['version'],$c['reason'],$c['decision']]))return null;
    }
    return $row;
}

function vp3_leadership_summary_v14(mixed $value):array
{
    if(!($v=vp3_leadership_safe_v14($value)))return ['unverified'=>true];
    $summary=['cases'=>count($v['cases']),'deferred'=>0,'omitted'=>0,'held'=>0,'risks'=>0,
        'unknown'=>0,'expired'=>0,'assigned'=>0,'unanswered'=>$v['unanswered'],'verified'=>$v['verified'],
        'unindexed'=>$v['overflow'],'supplied'=>count(array_filter($v['suppliers'],
            static fn($row)=>$row['state']==='available'))];
    foreach($v['cases'] as $c){
        $summary['held']+=(int)($c['decision']==='hold');
        $summary['deferred']+=(int)($c['decision']==='defer');
        $summary['assigned']+=(int)($c['decision']==='prepare');
        $summary['omitted']+=(int)(!$c['fact']||($c['shortlisted']&&!$c['sent']));
        $summary['risks']+=(int)($c['risk']==='at_risk');
        $summary['expired']+=(int)($c['risk']==='elapsed');
        $summary['unknown']+=(int)($c['risk']==='unknown');
    }
    return $summary;
}

/** Only committed assessments advance selection. A failed claim or a browser
 * refresh cannot change the cursor. This projection is never prompt input. */
function vp3_leadership_progress_v14(PDO $db,array $user,array $binding):array
{
    require_once __DIR__.'/agent-initiative-runtime-v1.php';
    $rows=vp3_initiative_runtime_assessment_rows_v1($db,(int)$user['id'],
        vp3_initiative_binding_agent_v1($binding),$binding,true,false,leadershipOnly:true);
    $row=$rows[0]??null;
    if(!$row||!vp3_initiative_runtime_assessment_v1($row))return [];
    $receipt=json_decode($row['result_json'],true);
    $index=vp3_leadership_safe_v14($receipt['ob1_leadership_v14']??null);
    return $index['progress']??[];
}

function vp3_leadership_pair_v14(string $to,string $from,array $left,array $right):string
{
    return vp3_leadership_digest_v14([$to,$from,$left['source_revision']??$left['revision']??'',
        $right['source_revision']??$right['revision']??'']);
}

/** Rank urgent dissent first, then rotate old and new requests together.
 * The scheduler rechecks the exact handoff ID at commit. Never consume a
 * role-only history entry if several cases could satisfy the same route. */
function vp3_leadership_pairs_v14(array &$packet,array &$steps,array $evidence,array $links,array &$progress):array
{
    $prior=$packet['review_contract']['optional_comparisons']['pairs']??[];
    $fresh=$steps['compare']??[];
    if(!$prior&&!$fresh)return [];
    $source=$packet;
    $source['evidence']=vp3_review_bound_sources_v8($source['evidence']??[],$evidence);
    $items=vp3_review_observations_v8($source);
    $roles=$pairs=$used=$stamps=$ranked=[];
    foreach($items as $ref=>$item){
        $role=str_starts_with($ref,'@report:')?vp3_role_report_id_v3($item):(vp3_initiative_source_specialist_v1($item)??'ob1');
        $rev=$item['source_revision']??$item['revision']??null;
        if(is_string($rev)&&preg_match('/^[a-f0-9]{64}$/D',$rev))$roles[$role][$rev]=$ref;
    }
    foreach($fresh as $pair){
        $to=$pair['reviewer'];$from=$pair['peer'];
        $stamp=vp3_leadership_pair_v14($to,$from,$items[$pair['source']],$items[$pair['peer_source']]);
        $urgent=in_array($pair['check'],VP3_PEER_CONFLICTS_V8,true);
        $ranked[$stamp]=[$urgent?0:1,$progress[$stamp]??0,1,$stamp,$to,$from,$pair];
    }
    foreach($prior as $row){
        $to=$row['to'];$from=$row['from'];
        if(!isset($links[$to][$from])||count($roles[$to]??[])!==1||count($roles[$from]??[])!==1)continue;
        $left=reset($roles[$to]);$right=reset($roles[$from]);
        $stamp=vp3_leadership_pair_v14($to,$from,$items[$left],$items[$right]);
        $handoff=vp3_leadership_digest_v14(['handoff',$links[$to][$from]]);
        // An unanswered offer never migrates to the next order on a route.
        if(isset($progress[$handoff])&&$progress[$handoff]!==$stamp)continue;
        $progress[$handoff]=$stamp;
        $row+=['source'=>$left,'peer_source'=>$right];
        $ranked[$stamp]=[$ranked[$stamp][0]??1,$progress[$stamp]??0,0,$stamp,$to,$from,$row];
    }
    sort($ranked);
    unset($steps['compare']);
    foreach($ranked as [,, $direct,$stamp,$to,$from,$row]){
        if(isset($used[$to])||isset($used[$from]))continue;
        if($direct)$steps['compare'][]=$row;
        else $pairs[]=$row;
        $stamps[$to]=$stamp;
        $used[$to]=$used[$from]=true;
        if(count($stamps)>=VP3_PEER_LIMIT_V8)break;
    }
    if($pairs)$packet['review_contract']['optional_comparisons']['pairs']=$pairs;
    else unset($packet['review_contract']['optional_comparisons']);
    return $stamps;
}

function vp3_leadership_advance_v14(array $trace,array $checks,int $run):array
{
    $progress=$trace['progress']??[];
    $ideas=$progress['ideas']??0;$parents=$progress['parents']??0;
    unset($progress['ideas'],$progress['parents']);
    foreach($trace['stamps']??[] as $role=>$stamp){
        $offer=$trace['offers'][$role]??[];
        if(empty($offer['peer_transmitted']))continue;
        // A delivered, unanswered offer yields to a fresh peer on the next
        // pass, without granting a contribution or closing the handoff.
        unset($progress[$stamp]);
        $progress[$stamp]=2*$run+(int)(!empty($offer['peer_replied'])&&!empty($checks[$role]['peer']));
    }
    return compact('ideas','parents')+array_slice($progress,-64,null,true);
}

/** Compare even when the initial observation set was empty. Preserve an
 * independent job when the changed proof can be isolated to its own case. */
function vp3_leadership_changed_v14(array $before,array $after):array
{
    $changes=[];
    foreach(array_keys($before+$after) as $key){
        if(($before[$key]??null)===($after[$key]??null))continue;
        foreach([$before[$key]??null,$after[$key]??null] as $entry){
            if(!$entry)continue;
            $changes[$entry['source']]=['source'=>$entry['source'],'next'=>'verify'];
        }
    }
    return $changes;
}

/** A page of older ideas may not resurrect a newer receipt's decision.
 * The comparison is deliberately conservative when history is incomplete. */
function vp3_leadership_newer_v14(PDO $db,array $user,array $binding,int $id,array $idea):bool
{
    $q=$db->prepare("SELECT r.goal,a.result_json FROM agent_workflow_runs r JOIN agent_workflow_actions a
        ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id AND a.sequence_no=1
        WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=? AND r.id>?
          AND r.source_kind='agent_initiative' AND r.capability_key='initiative.plan'
          AND r.status='completed' AND a.status='completed' AND a.result_json LIKE ?
          ORDER BY r.id DESC LIMIT 26");
    $q->execute([(int)$user['id'],(string)vp3_initiative_binding_agent_v1($binding),$id,
        '%'.$idea['id'].'%']);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)>25)return true;
    foreach($rows as $row){
        if((json_decode($row['goal'],true)['binding']??null)!==$binding)continue;
        $result=json_decode($row['result_json'],true);
        foreach($result['initiative_tool_result']['output']['opportunities']??[] as $other){
            if(($other['tool']??null)!==$idea['tool']||($other['primary']??null)!==$idea['primary'])continue;
            if(!is_string($other['objective']??null)||vp3_leadership_objective_v14($idea)===vp3_leadership_objective_v14($other))return true;
        }
    }
    return false;
}
