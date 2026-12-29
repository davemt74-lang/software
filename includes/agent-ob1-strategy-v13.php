<?php
declare(strict_types=1);

require_once __DIR__.'/agent-ob1-scheduling-v9.php';
require_once __DIR__.'/agent-idea-intent-v8.php';

/** A configured future slot is a risk estimate. It never advances a worker,
 * proves a pass ran, or supplies a missing deadline. */
function vp3_strategy_next_pass_v13(int $now,?array $schedule=null):int
{
    if($schedule===null){
        if(!defined('STONEFELLOW_ROOT'))return 0;
        require_once __DIR__.'/agent-worker-interval-v1.php';
        $schedule=vp3_worker_interval_read_v1(STONEFELLOW_ROOT.'/private/runtime-v125/workers');
    }
    $start=$schedule['started']??0;
    $seconds=$schedule['seconds']??0;
    if(!is_int($start)||$start<=0||$start>$now||!in_array($seconds,[60,300,900],true))return 0;
    return $start+$seconds>$now?$start+$seconds:0;
}

function vp3_strategy_timing_v13(mixed $deadline,int $now,int $next):array
{
    $deadline=is_int($deadline)&&$deadline>0&&$deadline<100000000000?$deadline:0;
    $missed=$deadline>0&&$deadline<=$now;
    $atRisk=$deadline>$now&&$next>=$deadline;
    $reason=match(true){
        !$deadline=>'normal_order',$missed=>'deadline_elapsed',$deadline<=$now+600=>'imminent_override',
        $deadline<=$now+3600=>'near_deadline',default=>'future_deadline',
    };
    return ['deadline_at'=>$deadline,'next_review_at'=>max(0,$next),'missed'=>$missed,
        'at_risk'=>$atRisk,'priority_reason'=>$reason];
}

/** Earliest verified supporting fact counts as well as the primary fact.
 * Keep provider order for equal deadlines and ordinary work. */
function vp3_strategy_order_v13(array $jobs,array $evidence,int $now):array
{
    $ranked=[];
    foreach($jobs as $job){
        $deadline=vp3_ob1_deadline_v9(array_intersect_key($evidence,array_flip($job['refs'])),$now);
        $ranked[]=['job'=>$job,'deadline'=>$deadline,'rank'=>$deadline&&$deadline<=$now+3600?$deadline:PHP_INT_MAX];
    }
    usort($ranked,static fn($a,$b)=>$a['rank']<=>$b['rank']);
    return $ranked;
}

/** Only generic, reversible private work uses intent to separate choices.
 * Native adapters retain their own work identities and permission gates. */
function vp3_strategy_work_key_v13(array $binding,array $job,array $selected):string
{
    $key=[$binding,$job['tool'],$job['primary'],$selected];
    if($job['tool']==='work.prepare_private'){
        // The primary revision and the normalized objective identify a
        // retry. The entire dependency map stays in the private goal and
        // must be re-verified on every use, including any supporting facts.
        $key[3]=array_intersect_key($selected,[$job['primary']=>true]);
        $key[]=vp3_idea_intent_v8($job['focus'])['key'];
    }
    return hash('sha256',json_encode($key,JSON_THROW_ON_ERROR));
}

/** All narrative stays in the scoped, validated private assessment. Store
 * a fixed vocabulary and opaque IDs in the decision index. */
function vp3_strategy_receipt_v13(int $owner,array $payload,array $result,array $admissions,int $assigned,
    bool $held,bool $reportOnly,int $now,?int $next=null):array
{
    $timing=vp3_strategy_timing_v13($payload['_deadline_v9']??0,$now,$next??vp3_strategy_next_pass_v13($now));
    $pending=0;$cases=[];
    foreach($result['output']['opportunities']??[] as $row){
        $pending+=(int)($row['status']==='considered');
        $cases[]=[$row['tool'],$row['primary'],vp3_idea_intent_v8($row['objective'])['key']];
    }
    $revisions=$payload['sources']??[];ksort($revisions);
    if(!$cases)$cases=array_keys($revisions);
    sort($cases);
    $case=hash('sha256',json_encode([$owner,$payload['binding'],$cases],JSON_THROW_ON_ERROR));
    $version=hash('sha256',json_encode([$case,$revisions,$payload['_role_guard_v3']??null,
        $payload['ob1_reports_v9']??null,$result['output']['ob1_inputs']??[]],JSON_THROW_ON_ERROR));
    $decision=match(true){$assigned>0=>'prepare',$reportOnly||isset($result['output']['finding'])=>'observe',default=>'wait'};
    $alternative=$decision==='prepare'?'wait':'prepare';
    $trigger=match(true){$held=>'resolve_conflict',$pending>0=>'review_capacity',$assigned>0=>'child_receipt',
        $reportOnly=>'authorized_assessment',default=>'changed_evidence'};
    return compact('case','version','decision','alternative','trigger','pending','assigned','held','reportOnly')
        +['existing'=>count(array_filter($admissions,static fn($s)=>$s==='existing'))]+$timing;
}

function vp3_strategy_safe_v13(array $value):?array
{
    foreach(['case','version'] as $k)if(!is_string($value[$k]??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$value[$k]))return null;
    foreach(['decision'=>['prepare','observe','wait'],'alternative'=>['prepare','wait'],
        'trigger'=>['resolve_conflict','review_capacity','child_receipt','authorized_assessment','changed_evidence'],
        'priority_reason'=>['normal_order','deadline_elapsed','imminent_override','near_deadline','future_deadline']] as $k=>$choices)
        if(!in_array($value[$k]??null,$choices,true))return null;
    foreach(['assigned','pending','existing','deadline_at','next_review_at'] as $k)
        if(!is_int($value[$k]??null)||$value[$k]<0||$value[$k]>(str_ends_with($k,'_at')?99999999999:8))return null;
    foreach(['held','reportOnly','at_risk','missed'] as $k)if(!is_bool($value[$k]??null))return null;
    return count($value)===15&&(!$value['reportOnly']||!$value['assigned'])?$value:null;
}

/** Re-offer a private proposal, never an assignment or a permission. Require
 * the same owner/Chat binding, role grant, exact current revisions, a matching
 * completed Cloud receipt and today's source/tool parser. Never restore a
 * rationale as an instruction. A new assessment must select any child. */
function vp3_strategy_pending_v13(array $rows,array $payload,array $evidence,array $tools,array $feedback,?callable $eligible=null):array
{
    require_once __DIR__.'/agent-ob1-leadership-v14.php';
    $guard=$payload['_role_guard_v3']['digest']??null;
    if(!$guard||empty($tools['work.prepare_private']['ready']))return [];
    $seen=$out=[];
    foreach($rows as $row){
        $old=json_decode((string)$row['goal'],true);
        if(($old['binding']??null)!==$payload['binding']||($old['_role_guard_v3']['digest']??null)!==$guard
            ||!vp3_initiative_runtime_assessment_v1($row))continue;
        $stored=json_decode($row['result_json'],true);
        $result=$stored['initiative_tool_result']??null;
        if(!is_array($result)||!($result=vp3_initiative_brainstorm_tool_result_v1($result)))continue;
        foreach($result['output']['opportunities']??[] as $idea){
            $id=vp3_leadership_objective_v14($idea);
            if(isset($seen[$id])||$idea['tool']!=='work.prepare_private')continue;
            foreach($idea['source_revisions'] as $ref=>$rev)
                if(($evidence[$ref]['revision']??null)!==$rev||($old['sources'][$ref]??null)!==$rev)continue 2;
            $seen[$id]=true;
            if($idea['status']!=='considered')continue;
            $entry=array_intersect_key($idea,array_flip(['tool','primary','refs','objective','rationale']));
            $checked=vp3_initiative_brainstorm_opportunity_v1((object)$entry,$evidence,['work.prepare_private'],$tools);
            if(!$checked||!vp3_creative_feedback_allows_v1($checked,$feedback,$evidence))continue;
            if($eligible&&!$eligible($checked,$row,$idea))continue;
            unset($checked['rationale']);
            $out[]=$checked;
            if(count($out)===3)return $out;
        }
    }
    return $out;
}
