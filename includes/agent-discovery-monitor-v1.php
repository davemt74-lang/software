<?php
declare(strict_types=1);

require_once __DIR__.'/main-feed-v1.php';

/** Retain small aggregate benchmarks, independently of the eight-entry decision history.
 * A previous release supplies its saved comparison until the next owner decision. */
function vp3_monitor_benchmark_v1(array $event,array $groups=[]): ?array
{
    $bench=[];
    if(isset($event['measure']))$bench[$event['measure']['metric']]=$event['measure']['during'];
    foreach($groups as $g)if(isset($g['delta'])&&$g['delta']>=0&&$g['during'][0]*2>$g['during'][1])$bench[$g['metric']]=$g['during'];
    [$hits,$n]=$event['during'];
    if($n>=3&&$hits*2>$n)$bench['ratings']=[$hits,$n];
    if(!$bench)return null;
    return ['at'=>$event['at'],'style'=>$event['to'],'bench'=>$bench,'quiet'=>null,'notify'=>false,'sent'=>null,'repair'=>null,'previous'=>null];
}

function vp3_monitor_saved_v1(array $b): ?array
{
    if(isset($b['monitor']))return $b['monitor'];
    foreach($b['history'] as $entry){
        if($entry['decision']==='undo')return null;
        if($entry['decision']==='kept')return $entry['to']===$b['style']?vp3_monitor_benchmark_v1($entry):null;
    }
    return null;
}

function vp3_monitor_scores_valid_v1(mixed $bench): bool
{
    if(!is_array($bench)||!$bench)return false;
    foreach($bench as $k=>$s){
        if(($k!=='ratings'&&!isset(vp3_outcome_operations_v1()[$k]))||!is_array($s)||array_keys($s)!==[0,1]
            ||!is_int($s[0])||!is_int($s[1])||$s[1]<3||$s[1]>5||$s[0]>$s[1]||$s[0]*2<=$s[1])return false;
    }
    return true;
}

function vp3_monitor_valid_v1(mixed $v,array $b): bool
{
    $hash=static fn($s)=>is_string($s)&&preg_match('/^[a-f0-9]{64}$/D',$s);
    if(!is_array($v)||array_keys($v)!==['at','style','bench','quiet','notify','sent','repair','previous']
        ||!is_int($v['at'])||$v['at']<1||$v['style']!==($b['style']??null)||!is_bool($v['notify'])
        ||($v['quiet']!==null&&!$hash($v['quiet'])))return false;
    if(!vp3_monitor_scores_valid_v1($v['bench']))return false;
    $prior=$v['previous'];
    if($prior!==null&&(!is_array($prior)||array_keys($prior)!==['at','style','bench']
        ||!is_int($prior['at'])||$prior['at']<1||!is_string($prior['style'])||$prior['style']!==($b['previous']??null)
        ||!vp3_monitor_scores_valid_v1($prior['bench'])))return false;
    $sent=$v['sent'];$repair=$v['repair'];
    if($sent!==null&&(!is_array($sent)||array_keys($sent)!==['at','token','post']||!$hash($sent['token'])
        ||!is_int($sent['at'])||$sent['at']<1||!is_int($sent['post'])||$sent['post']<1))return false;
    return $repair===null||(!empty($b['test'])&&is_array($repair)&&array_keys($repair)===['metric','token']
        &&is_string($repair['metric'])&&isset($v['bench'][$repair['metric']])&&$hash($repair['token']));
}

/** The same classifier serves the dashboard, sharing, approvals and the optional feed notice.
 * A new decision is offered only for a material drop with at least two distinct misses.
 * Acknowledgements follow the exact contributing observations, never an unrelated Chat turn. */
function vp3_monitor_compare_v1(array $saved,array $before,array $ratings): array
{
    $series=$before['series'];$series['ratings']=vp3_response_score_v1($ratings);
    $worst=null;$items=[];$priority=-1;
    foreach($saved['bench'] as $key=>$benchmark){
        [$hits,$total]=$benchmark;
        [$ok,$n]=$series[$key]??[0,0];
        $delta=$n<3?null:(int)round(100*($ok/$n-$hits/$total));
        $level=match(true){
            $delta===null=>'collecting',
            $delta<=-20&&$n-$ok>=2=>'decline',
            $delta<0=>'watching',
            default=>'steady'
        };
        $score=match($level){'decline'=>400-$delta,'watching'=>200-$delta,'steady'=>100,default=>$n};
        $item=['metric'=>$key,'label'=>$key==='ratings'?'Helpful replies':vp3_outcome_operations_v1()[$key],
            'benchmark'=>$benchmark,'recent'=>[$ok,$n],'delta'=>$delta,'level'=>$level];
        $items[]=$item;
        if($score>$priority){$worst=$item;$priority=$score;}
    }
    $metric=$worst['metric'];$token=null;$style=null;
    if($worst['level']==='decline'){
        $observations=[];
        if($metric==='ratings'){
            foreach($ratings as $r)$observations[]=[$r['reply'],$r['hash'],$r['choice']];
        }else{
            foreach($before['rows'] as $r)if($r['metric']===$metric&&in_array($r['state'],['completed','cancelled','failed'],true))
                $observations[]=[$r['reply'],$r['state']];
        }
        $token=hash('sha256',json_encode([$saved['at'],$saved['style'],$metric,$worst['benchmark'],$observations],JSON_THROW_ON_ERROR));
        $choice=vp3_response_recommend_v1($ratings,$saved['style']);
        $style=$choice['style']??(in_array($metric,['task','ratings'],true)?'next':'proof');
        if($style===$saved['style'])$style='example';
    }
    $sent=$saved['sent'];
    return $worst+['at'=>$saved['at'],'metrics'=>$items,'token'=>$token,'suggested'=>$style,
        'attention'=>$token!==null&&$token!==$saved['quiet'],'notify'=>$saved['notify'],
        'post'=>$token!==null&&($sent['token']??null)===$token?$sent['post']:0];
}

/** Recovery must be demonstrated on the weak measure itself. Other successful
 * actions or a handful of good ratings cannot substitute for it. */
function vp3_monitor_recovery_v1(array $saved,array $monitor,array $during,array $ratings): ?array
{
    $repair=$saved['repair'];
    if(!$repair)return null;
    $key=$repair['metric'];$target=$saved['bench'][$key];
    $now=$key==='ratings'?vp3_response_score_v1($ratings):($during['series'][$key]??[0,0]);
    $valid=$repair['token']===$monitor['token'];
    $reached=$valid&&$now[1]>=3&&$now[0]*$target[1]>=$target[0]*$now[1];
    return ['label'=>$key==='ratings'?'Helpful replies':vp3_outcome_operations_v1()[$key],
        'target'=>$target,'during'=>$now,'valid'=>$valid,'reached'=>$reached];
}

/** A read-only snapshot for an authorized specialist. Never include task titles,
 * question text, reply content or a per-message identifier in the overview. */
function vp3_monitor_live_v1(PDO $pdo,array $user,int $agent,int $cid,string $kind,array $b): ?array
{
    if($b['paused']||$b['test']||!($saved=vp3_monitor_saved_v1($b)))return null;
    $links=$b['progress']['links']??[];
    $pairs=vp3_response_pairs_v1($pdo,(int)$user['id'],$agent,$cid,$kind,$b['style'],$b['after'],[...$b['ratings'],...$links],0,0,$b,$user);
    $ratings=array_filter($b['ratings'],static fn($r)=>($pairs[$r['question']]['hash']??null)===$r['hash']);
    $tasks=vp3_outcome_tasks_v1($pdo,$user,$agent,$cid,array_column($links,'task'));
    $seen=[];$prior=vp3_outcome_summary_v1($pairs,$links,$tasks,$seen);
    return vp3_monitor_compare_v1($saved,$prior,$ratings);
}

function vp3_monitor_summary_v1(?array $monitor): ?array
{
    return $monitor?array_intersect_key($monitor,array_flip(['level','label','benchmark','recent','delta','attention'])):null;
}

function vp3_monitor_feed_v1(PDO $pdo,int $owner,int $aid,int $cid): bool
{
    if(!schema_metadata_table_exists($pdo,'agent_main_feeds_v1'))return false;
    $feed=vp3_saved_main_feed_v1($pdo,$owner);
    return $feed&&$feed['agent_id']===$aid&&$feed['conversation_id']===$cid;
}

/** Fast path for accounts with no kept preferences. The foreground poll returns
 * only active review targets. The worker selects only opt-in proactive roles. */
function vp3_monitor_attention_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,bool $worker=false): array
{
    if(!table_exists('agent_personal_settings_v1'))return [];
    $q=$pdo->prepare("SELECT specialist,body_json FROM agent_personal_settings_v1 WHERE owner_user_id=?
        AND agent_id=? AND setting_name='response_learning' ORDER BY specialist LIMIT 32");
    $q->execute([(int)$user['id'],$aid]);
    $items=[];$permissions=null;$now=time();
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $k=$row['specialist'];$b=json_decode($row['body_json'],true,12);
        if(!vp3_response_valid_v1($k,$b)||$b['paused']||$b['test']||!($saved=vp3_monitor_saved_v1($b)))continue;
        if($worker&&(!$saved['notify']||($saved['sent']['at']??0)>$now-86400))continue;
        if($permissions===null){
            $management=vp3_specialist_management_state_v1($pdo,$user);
            if(!$management['ready'])return [];
            $permissions=array_column($management['specialists'],null,'id');
        }
        $access=$permissions[$k]??null;
        if(empty($access['allowed'])||empty($access['rail_visible'])||($worker&&$access['activity_mode']!=='proactive')
            ||$b['stamp']!==vp3_response_stamp_v1($scope,$access))continue;
        $m=vp3_monitor_live_v1($pdo,$user,$aid,$cid,$k,$b);
        if(empty($m['attention'])||($worker&&$m['post']))continue;
        $items[]=['kind'=>$k,'message_id'=>$m['post']];
        if($worker)break;
    }
    return $items;
}

/** One optional private notice under the existing worker delivery gate.
 * Lock and verify again after candidate selection. No conversation creation. */
function vp3_monitor_pending_v1(PDO $pdo,array $user,array $policy): bool
{
    if($pdo->inTransaction()||empty($policy['enabled'])||empty($policy['revision'])||empty($policy['conversation_id'])
        ||!has_permission('chat.access',$user)||vp3_participant_scope_v1()!==null)return false;
    $uid=(int)$user['id'];$aid=vp3_initiative_binding_agent_v1($policy);$cid=(int)$policy['conversation_id'];
    $scope=hash('sha256',json_encode([$policy['revision'],$uid,$aid,$cid],JSON_THROW_ON_ERROR));
    if(!vp3_monitor_feed_v1($pdo,$uid,$aid,$cid)||vp3_initiative_policy_v1($user,$aid)!==$policy)return false;
    $candidate=vp3_monitor_attention_v1($pdo,$user,$aid,$cid,$scope,true)[0]??null;
    if(!$candidate)return false;
    $kind=$candidate['kind'];
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$uid,$aid,$cid,$scope,$kind,$policy){
        vp3_initiative_owner_lock_v1($pdo,$user);
        if(vp3_initiative_policy_v1($user,$aid)!==$policy)return false;
        $live=vp3_initiative_access_v1($pdo,$user,$policy);
        if(!has_permission('chat.access',$live)||vp3_initiative_report_gate_v1($pdo,$live,$cid,$aid)!=='ready'
            ||!vp3_agent_chat_conversation_v380($pdo,$cid,$uid,$aid?['id'=>$aid]:null,$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')
            ||!vp3_monitor_feed_v1($pdo,$uid,$aid,$cid))return false;
        $access=vp3_specialist_runtime_access_v1($pdo,$live,$kind,true);
        if(!$access['allowed']||!$access['ready']||empty($access['rail_visible']))return false;
        $row=vp3_personal_setting_read_v1($pdo,$uid,$aid,$kind,'response_learning',true);$b=$row['body'];
        if(!vp3_response_valid_v1($kind,$b)||$b['stamp']!==vp3_response_stamp_v1($scope,$access))return false;
        $m=vp3_monitor_live_v1($pdo,$live,$aid,$cid,$kind,$b);$now=time();
        if(empty($m['attention'])||!$m['notify']||$m['post']||($b['monitor']['sent']['at']??0)>$now-86400)return false;
        $name=vp3_specialist_catalog_v1()[$kind]['label'];
        $text=$name.' · '.$m['label'].' fell from '.implode('/',$m['benchmark']).' in the approved trial to '.implode('/',$m['recent'])
            .' recently. Review a suggested change in Specialists. Your current approach is still active.';
        $context=json_encode(['source'=>'specialist_review_v1','specialist'=>$kind],JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
            VALUES (?,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")->execute([$cid,$text,$context]);
        $b['monitor']['sent']=['at'=>$now,'token'=>$m['token'],'post'=>(int)$pdo->lastInsertId()];
        require_once __DIR__.'/owner-alert-events-v3.php';
        vp3_owner_alert_event_v3($pdo,(int)$uid,'agent_post',(string)$b['monitor']['sent']['post']);
        $pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$cid,$uid]);
        vp3_personal_setting_store_v1($pdo,$uid,$aid,$kind,'response_learning',$row['revision'],$b);
        return true;
    });
}
