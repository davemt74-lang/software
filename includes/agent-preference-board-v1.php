<?php
declare(strict_types=1);
require_once __DIR__.'/agent-preference-patterns-v1.php';

function vp3_pref_effect_v1(string $field,string $value):string
{
    if($field==='frequency')return $value==='manual'
        ?'Keep improvement summaries in the private review. Calls, reminders and other alerts are unchanged.'
        :'Allow at most one private improvement summary in seven days if Main Feed reports are enabled.';
    if($field==='priority')return $value==='cost'
        ?'Use recorded costs for comparable planner workflows. Phone projects have no cost metric and keep their own priority.'
        :'Rank comparable plans and supply the default for new phone comparisons. Saved project choices and active tests take precedence.';
    return VP3_PREF_CUES_V1[$value].' Applies to eligible private Main Feed replies with no more specific instruction.';
}

function vp3_pref_view_v1(array $b,int $revision,array $patterns,int $now):array
{
    $items=[];$used=0;$pending=0;
    foreach(VP3_PREF_FIELDS_V1 as $field=>$options){
        $name=$options[0];unset($options[0]);
        $p=$patterns[$field];$r=$b['rules'][$field]??null;$value=$r['value']??null;
        $expired=$r&&$r['until']<=$now;
        $status=match(true){
            !$r=>'default',$expired=>'expired',$b['paused']=>'paused',default=>'active'
        };
        if($status==='active')$used++;
        if($p['suggestion']===$value&&!$expired)$p['suggestion']=null;
        if($p['suggestion'])$pending++;
        unset($p['token']);
        $previous=$b['previous'][$field]??null;
        $votes=$r['votes']??[];$history=array_filter($b['history'],static fn($e)=>$e['field']===$field);
        $review=['approved'=>0,'changed'=>0,'dismissed'=>0,'rollback'=>0];
        foreach($history as $event)if(isset($review[$event['event']]))$review[$event['event']]++;
        $items[]=compact('field','name','options','status','value','review')+$p+[
            'origin'=>$r['origin']??null,'until'=>$r['until']??null,'since'=>$r['since']??null,
            'effect'=>$value?vp3_pref_effect_v1($field,$value):'',
            'previous'=>$previous&&$previous['until']>$now?$previous['value']:null,
            'results'=>count($votes),'helpful'=>count(array_filter(array_column($votes,1))),
            'warning'=>isset($votes[0])&&!$votes[0][1]];
    }
    $history=[];
    foreach($b['history'] as $h){
        $labels=VP3_PREF_FIELDS_V1[$h['field']];
        $history[]=['name'=>$labels[0],'choice'=>$labels[$h['value']],'event'=>$h['event'],'at'=>$h['at']];
    }
    $result=compact('revision','items','used','pending','history')+['paused'=>$b['paused']];
    return $result+['token'=>vp3_pref_hash_v1([$b['scope'],$result,array_column($patterns,'token')])];
}

function vp3_pref_board_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,array $input):array
{
    $uid=(int)$user['id'];$now=time();$op=$input['decision']??'review';
    vp3_pref_need_v1(vp3_participant_scope_v1()===null&&vp3_monitor_feed_v1($pdo,$uid,$aid,$cid),403);
    $principal=vp3_initiative_principal_v1($pdo,$user,$aid);
    vp3_pref_need_v1(knowledge_retrieval_v162_owner_session($user,$principal)&&has_permission('chat.access',$user),403);
    $fields=['review'=>[],'preview'=>['field','value'],'approve'=>['field','value','preview'],
        'dismiss'=>['field'],'undo'=>['field'],'remove'=>['field'],'pause'=>[],'resume'=>[],'forget'=>[]];
    vp3_pref_need_v1(is_string($op)&&isset($fields[$op]),422);
    $write=!in_array($op,['preview','review'],true);
    $allowed=['action','operation','scope','agent','owner','cid','csrf_token','decision',...$fields[$op]];
    if($op!=='review')array_push($allowed,'token','revision');
    if($write)$allowed[]='confirmed';
    vp3_pref_need_v1(!array_diff(array_keys($input),$allowed),422);
    vp3_pref_need_v1(!$write||($pdo->inTransaction()&&($input['confirmed']??null)===true),403);
    $row=vp3_pref_read_v1($pdo,$uid,$aid,$scope,$write);
    $revision=$row['revision'];$b=$row['body'];
    $evidence=$b['paused']?[]:vp3_pref_evidence_v1($pdo,$user,$aid,$cid,$b);
    $patterns=vp3_pref_patterns_v1($b,$evidence);
    $view=vp3_pref_view_v1($b,$revision,$patterns,$now);
    if($op==='review')return $view;
    vp3_pref_need_v1(($input['revision']??null)===$revision&&($input['token']??null)===$view['token']);
    if($op==='forget'){
        $b=vp3_pref_empty_v1($scope);$b['paused']=true;
        $b['after']=vp3_response_fence_v1($pdo,$cid);$evidence=[];
    }elseif($op==='pause'){
        vp3_pref_need_v1(!$b['paused']);$b['paused']=true;$evidence=[];
    }elseif($op==='resume'){
        vp3_pref_need_v1($b['paused']);$b['paused']=false;
        // Start with fresh observations. Keep only opaque exclusions for
        // still-visible past project outcomes, including the pause window.
        $b['after']=vp3_response_fence_v1($pdo,$cid);
        $evidence=vp3_pref_evidence_v1($pdo,$user,$aid,$cid,$b);
        foreach(['priority','frequency'] as $k)$b['omit'][$k]=array_keys($evidence[$k]??[]);
        $b['dismissed']=[];
    }else{
        $key=$input['field']??null;
        vp3_pref_need_v1(is_string($key)&&isset($patterns[$key]),422);
        vp3_pref_need_v1(!$b['paused']||$op==='remove');
        $pattern=$patterns[$key];$rule=$b['rules'][$key]??null;
        if($op==='preview'||$op==='approve'){
            $value=$input['value']??null;vp3_pref_need_v1(vp3_pref_choice_v1($key,$value),422);
            $effect=vp3_pref_effect_v1($key,$value);
            $token=vp3_pref_hash_v1([$view['token'],$key,$value,$effect]);
            if($op==='preview')return ['revision'=>$revision,'preview'=>compact('value','effect','token')];
            vp3_pref_need_v1(($input['preview']??null)===$token);
            $same=$rule&&$rule['value']===$value;
            if($rule&&!$same&&$rule['until']>$now)$b['previous'][$key]=$rule;
            elseif(!$same)unset($b['previous'][$key]);
            $b['rules'][$key]=['value'=>$value,'run'=>bin2hex(random_bytes(32)),'since'=>$now,'until'=>$now+90*86400,
                'origin'=>$pattern['suggestion']===$value?'suggestion':'owner','votes'=>[]];
            unset($b['dismissed'][$key]);
            vp3_pref_event_v1($b,$key,$value,$same?'renewed':($rule?'changed':'approved'),$now);
        }elseif($op==='dismiss'){
            vp3_pref_need_v1($pattern['suggestion']!==null&&(!$rule||$rule['value']!==$pattern['suggestion']||$rule['until']<=$now));
            $b['dismissed'][$key]=$pattern['token'];
            vp3_pref_event_v1($b,$key,$pattern['suggestion'],'dismissed',$now);
        }elseif($op==='undo'){
            vp3_pref_need_v1($rule!==null);
            vp3_pref_restore_v1($b,$key,$now,'restored');
            $b['dismissed'][$key]=$pattern['token'];
        }else{
            vp3_pref_need_v1($rule||$pattern['total']||$pattern['muted']||in_array($key,array_column($b['history'],'field'),true));
            unset($b['rules'][$key],$b['previous'][$key],$b['dismissed'][$key]);
            $b['history']=array_values(array_filter($b['history'],static fn($h)=>$h['field']!==$key));
            if(in_array($key,['priority','frequency'],true))$b['omit'][$key]=array_keys($evidence[$key]??[]);
            else $b['fences'][$key]=vp3_response_fence_v1($pdo,$cid);
            unset($evidence[$key]);
        }
    }
    $revision=vp3_personal_setting_store_v1($pdo,$uid,$aid,'directory','personal_preferences',$revision,$b);
    return vp3_pref_view_v1($b,$revision,vp3_pref_patterns_v1($b,$evidence),$now);
}
