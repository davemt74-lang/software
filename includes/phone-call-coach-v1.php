<?php
declare(strict_types=1);

/** Owner only. The live canvas can track objectives without starting the microphone or any model. */
function vp3_call_coach_plan_v1(PDO $pdo,array $scope,array $call,array $line,string $binding,int $contact):array
{
    if(!$contact||$call['transport_kind']!=='browser'||$call['state']!=='answered'||$call['ended_epoch']!==null
        ||!preg_match('/^CA[0-9a-f]{32}$/iD',(string)$call['provider_call_sid'])
        ||!preg_match('/^CA[0-9a-f]{32}$/iD',(string)$call['provider_child_sid'])
        ||!vp3_phone_browser_live_call_v1($pdo,$call))vp3_call_review_unavailable_v1();
    $data=vp3_call_learning_v1($pdo,$scope,$binding,$contact,$call['peer_e164'],$line,$call,null,'load',['mode'=>'load']);
    if(!$data['available'])vp3_call_review_unavailable_v1();
    $trial=$data['improvement'];
    $goals=[];
    $add=static function(string $text,string $origin)use(&$goals):void{
        $key=vp3_operator_trial_key_v1($text);
        if(count($goals)<12&&!isset($goals[$key]))$goals[$key]=['key'=>$key,'text'=>$text,'origin'=>$origin];
    };
    $methods=[];
    if(in_array($trial['state'],['trying','kept'],true)){
        $add($trial['goal'],'approved');
        $methods[]=['goal'=>vp3_operator_trial_key_v1($trial['goal']),'version'=>$trial['version'],
            'title'=>$trial['state']==='trying'?'Approved trial':'Approved guidance','approach'=>$trial['instruction']];
    }
    foreach(vp3_call_learning_goals_v1($pdo,$call,$contact,$line,null) as $question)$add($question,'agenda');
    foreach($data['open'] as $goal)$add($goal['text'],'open');
    foreach($data['strategies'] as $s){
        $methods[]=['goal'=>'','version'=>$s['version'],'title'=>$s['title'],'approach'=>$s['approach'],
            'recommended'=>$s['version']===$data['suggested_version'],'wins'=>$s['wins'],'rated'=>$s['rated']];
    }
    $goals=array_values($goals);
    $source=vp3_call_learning_source_v1($call);
    // Even equivalent-looking text from another call, assignment or version needs a new preview.
    $token=hash('sha256',json_encode([$source,$binding,$goals,$methods],JSON_THROW_ON_ERROR));
    return ['call_id'=>$call['public_id'],'contact_id'=>$contact,'binding'=>$binding,'goals'=>$goals,'methods'=>$methods,'token'=>$token];
}

function vp3_call_coach_conflict_v1():never
{
    vp3_phone_workspace_error_v1('operator_coach_changed',409,'Call coaching changed. Refresh the objectives and review the selected approach.');
}

/** Only identifiers cross from the browser. Resolve the exact approved content again under the owner lock. */
function vp3_call_coach_context_v1(PDO $pdo,array $scope,array $call,mixed $selection):array
{
    if(!is_array($selection)||count($selection)!==3||!is_string($selection['method']??null))vp3_call_coach_conflict_v1();
    $plan=vp3_call_review_request_v1($pdo,$scope,['mode'=>'coach','call_id'=>$call['public_id'],
        'conversation_id'=>$scope['conversation_id'],'agent_id'=>$scope['agent_id']]);
    if(($selection['token']??null)!==$plan['token'])vp3_call_coach_conflict_v1();
    $goal=null;$method=null;
    foreach($plan['goals'] as $item)if($item['key']===($selection['goal']??null))$goal=$item;
    if(!$goal)vp3_call_coach_conflict_v1();
    $context=['objective'=>$goal['text']];
    if($selection['method']!==''){
        foreach($plan['methods'] as $item)if($item['version']===$selection['method'])$method=$item;
        if(!$method||($method['goal']!==''&&$method['goal']!==$goal['key']))vp3_call_coach_conflict_v1();
        $context['approach']=$method['approach'];
    }
    return ['context'=>$context,'binding'=>$plan['binding'],'goal'=>$goal['key']];
}

/** A private receipt cannot be converted into a voice grant. Never persist captions or generated wording. */
function vp3_call_coach_proof_v1(array $assist,array $call,string $binding,int $seq,string $key):string
{
    return hash_hmac('sha256',json_encode(['private-coach-v1',vp3_call_learning_source_v1($call),$binding,$seq,$key],JSON_THROW_ON_ERROR),$assist['receipt_secret']);
}

/** Grade on explicit feedback save only. Old clients retain a rating only while its objective remains. */
function vp3_call_coach_grades_v1(PDO $pdo,array $input,array $saved,array $goals,array $call,string $binding):array
{
    $keys=[];
    foreach($goals as $goal)$keys[vp3_operator_trial_key_v1($goal['text'])]=$goal['status'];
    $old=$saved['coaching']??[];
    if(!array_key_exists('coaching',$input))
        return array_values(array_filter($old,static fn($r)=>isset($keys[$r['goal']])));
    $grades=$input['coaching'];
    if(!is_array($grades)||!array_is_list($grades)||count($grades)>2)vp3_call_coach_conflict_v1();
    $out=[];$assist=null;
    foreach($grades as $r){
        $seq=$r['seq']??null;$goal=$r['goal']??null;$rating=$r['rating']??null;
        if(!is_int($seq)||$seq<1||isset($out[$seq])||!is_string($goal)||!isset($keys[$goal])
            ||!in_array($rating,['helped','unhelpful','used','dismissed'],true))vp3_call_coach_conflict_v1();
        if(!array_filter($old,static fn($o)=>$o['seq']===$seq&&$o['goal']===$goal)){
            $assist??=vp3_operator_live_assist_row_v1($pdo,(int)$call['id']);
            if(!$assist||!is_string($r['proof']??null)||!hash_equals(vp3_call_coach_proof_v1($assist,$call,$binding,$seq,$goal),$r['proof']))
                vp3_call_coach_conflict_v1();
        }
        $out[$seq]=compact('seq','goal','rating');
    }
    return array_values($out);
}

function vp3_call_coach_stats_v1(array $rows):array
{
    $s=['used'=>0,'helped'=>0,'rated'=>0,'dismissed'=>0,'assessed'=>0,'achieved'=>0];
    foreach($rows as $row){
        $used=[];
        foreach($row['lesson']['coaching']??[] as $r){
            if($r['rating']==='dismissed'){++$s['dismissed'];continue;}
            ++$s['used'];$used[$r['goal']]=true;
            if($r['rating']!=='used')++$s['rated'];
            if($r['rating']==='helped')++$s['helped'];
        }
        // Two prompts about the same goal still produce just one outcome on this call.
        foreach($row['lesson']['goals'] as $g){
            if(!$used||$g['status']==='unknown'||!isset($used[vp3_operator_trial_key_v1($g['text'])]))continue;
            ++$s['assessed'];
            if($g['status']==='achieved')++$s['achieved'];
        }
    }
    return $s;
}
