<?php
declare(strict_types=1);
require_once __DIR__.'/agent-preferences-v1.php';

// The phone workspace and the improvement board call the same decision
// function. Bind an inherited priority to the actual private principal.
function vp3_pref_phone_v1(PDO $pdo,array $ctx):?array
{
    [$uid,$aid,$cid]=$ctx;
    try{
        if(!schema_metadata_table_exists($pdo,'agent_personal_settings_v1'))return null;
        $row=vp3_personal_setting_read_v1($pdo,$uid,$aid,'directory','personal_preferences');
        if(!$row['revision']||empty($row['body']['rules']['priority']))return null;
        require_once __DIR__.'/agent-initiative-v1.php';
        require_once __DIR__.'/agent-discovery-learning-v1.php';
        if(!vp3_monitor_feed_v1($pdo,$uid,$aid,$cid))return null;
        [$user,$principal]=vp3_dispatch_actor_v1($pdo,$ctx);
        if(vp3_participant_scope_v1()!==null||!knowledge_retrieval_v162_owner_session($user,$principal))return null;
        $binding=vp3_initiative_policy_v1($user,$aid);
        if(empty($binding['enabled'])||($binding['conversation_id']??null)!==$cid||vp3_initiative_binding_agent_v1($binding)!==$aid)return null;
        $scope=vp3_pref_hash_v1([$binding['revision'],$uid,$aid,$cid]);
        $rule=vp3_pref_live_v1($pdo,$uid,$aid,$cid,$scope)['priority']??null;
        if(!$rule||!isset(VP3_DECISION_GOALS_V1[$rule['value']])||!vp3_everyday_profile_v1($pdo,$user,$aid,$scope,'tasks'))return null;
        return ['goal'=>$rule['value'],'run'=>$rule['run']];
    }catch(Throwable $e){error_log('Phone priority unavailable ['.get_class($e).'].');return null;}
}

/** Rank only sufficiently observed alternatives. A priority may break a tie,
 * but cannot excuse worse completion, quality or budget compliance. */
function vp3_pref_rank_v1(array $prior,?array $rule,array $spec,int $now):array
{
    if(!$rule||$spec['mode']!=='auto'||$prior['requireChoice'])return $prior;
    $field=$rule['value'];$name=VP3_PREF_FIELDS_V1['priority'][$field];
    $prior['priority']=$name;
    $a=$prior['comparison']['parallel'];$b=$prior['comparison']['sequence'];
    if(min($a['starts'],$b['starts'])<3||!$a['finished']||!$b['finished']||$a['veto']||$b['veto']){
        $prior['reason']=$name.' needs two eligible workflows with at least three starts each. '.$prior['reason'];
        return $prior;
    }
    $measure=static function(array $s)use($field):float{
        return match($field){
            'speed'=>(float)$s['minutes'],'cost'=>(float)$s['meanCost'],'interruptions'=>(float)$s['changes'],
            'accuracy'=>1-$s['firstPassRate'],'quality'=>1-$s['wins']/$s['starts']
        };
    };
    $left=$measure($a);$right=$measure($b);
    if(abs($left-$right)<1e-8){
        $prior['reason']=$name.' is tied. '.$prior['reason'];return $prior;
    }
    [$best,$other,$pick]=$left<$right?[$a,$b,'parallel']:[$b,$a,'sequence'];
    $worse=static fn($key)=>$best[$key]*$other['starts']<$other[$key]*$best['starts'];
    if($worse('wins')||$worse('finished')||$best['over']*$other['starts']>$other['over']*$best['starts']
        ||($spec['budget']!==null&&$best['meanCost']>$spec['budget'])
        ||($best['minutes']*60>$spec['due']-$now&&$other['minutes']*60<=$spec['due']-$now)){
        $prior['requireChoice']=true;
        $prior['reason']=$name.' conflicts with results, budget or timing. Review both workflows and choose explicitly.';
        return $prior;
    }
    $prior['suggested']=$pick;
    $prior['reason']='Approved priority · '.$name.'. '.$best['name'].' compared with '.$other['name'].'. Average time '
        .$best['minutes'].' vs '.$other['minutes'].' min, cost $'.number_format($best['meanCost']/100,2).' vs $'
        .number_format($other['meanCost']/100,2).', interventions '.$best['changes'].' vs '.$other['changes']
        .'. Clean finishes '.$best['wins'].'/'.$best['starts'].' vs '.$other['wins'].'/'.$other['starts'].'.';
    $prior['applied']=true;
    return $prior;
}

function vp3_pref_close_v1(PDO $pdo,int $uid,int $aid,string $scope,array $p,array $h):void
{
    if(!isset($p['preference']))return;
    $clean=$h['closed']&&!$h['late']&&!$h['over']&&!in_array(false,$h['clean'],true);
    vp3_pref_vote_v1($pdo,$uid,$aid,$scope,['priority'=>$p['preference']],$h['id'],$clean);
}
