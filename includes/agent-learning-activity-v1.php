<?php
declare(strict_types=1);

/**
 * Small arithmetic programs only. No source evaluation, calls, loops, property
 * access or I/O. Repeat the calculation here so a client cannot forge output.
 */
function vp3_learning_run_v1(array $code,array $values): ?float
{
    if(!array_is_list($code)||count($code)<3||count($code)>31||!array_is_list($values)||!$values||count($values)>4)return null;
    $used=[];$stack=[];
    foreach($code as $token){
        if(is_int($token)&&abs($token)<=100000){
            $stack[]=(float)$token;
        }elseif(is_string($token)&&preg_match('/^x([0-3])$/D',$token,$m)&&isset($values[(int)$m[1]])){
            $used[$token]=true;$stack[]=(float)$values[(int)$m[1]];
        }elseif(count($stack)>=2&&in_array($token,['+','-','*','/'],true)){
            $b=array_pop($stack);$a=array_pop($stack);
            if($token==='/'&&abs($b)<1e-9)return null;
            $v=match($token){'+'=>$a+$b,'-'=>$a-$b,'*'=>$a*$b,'/'=>$a/$b};
            if(!is_finite($v)||abs($v)>1e12)return null;
            $stack[]=$v;
        }else return null;
    }
    return count($used)===count($values)&&count($stack)===1?$stack[0]:null;
}

function vp3_learning_snippet_v1(array $raw): ?array
{
    $inputs=$raw['inputs']??null;$code=$raw['program']??null;
    if(!is_array($inputs)||!array_is_list($inputs)||!$inputs||count($inputs)>4||!is_array($code))return null;
    $fields=[];
    foreach($inputs as $input){
        if(!is_array($input)||count($input)!==4||!($label=vp3_discovery_text_v1($input['label']??null,32)))return null;
        foreach(['min','max','initial'] as $key)if(!is_int($input[$key]??null)||abs($input[$key])>10000)return null;
        if($input['min']>=$input['max']||$input['initial']<$input['min']||$input['initial']>$input['max'])return null;
        $fields[]=['label'=>$label]+$input;
    }
    if(count(array_unique(array_column($fields,'label')))!==count($fields)
        ||vp3_learning_run_v1($code,array_column($fields,'initial'))===null
        ||!($output=vp3_discovery_text_v1($raw['output']??null,40)))return null;
    return ['inputs'=>$fields,'program'=>$code,'output'=>$output];
}

function vp3_learning_mode_v1(array $activity): string
{
    return count($activity['choices'])>2||count($activity['axes']??$activity['inputs']??[])>2
        ||count($activity['program']??[])>15?'modal':'inline';
}

function vp3_learning_current_v1(PDO $pdo,array $live,int $aid,array $trial,?array &$material=null): bool
{
    $basis=$trial['basis']??[];
    if(!$basis||($trial['expires']??0)<=time())return false;
    if(isset($trial['education'])){
        // Owner-requested activities are self-contained. Linked media and excerpts are resolved separately at read time.
        require_once __DIR__.'/agent-specialist-runtime-v1.php';
        $family=$trial['education']['family']??'';
        return isset(vp3_specialist_catalog_v1()[$family])&&vp3_specialist_runtime_access_v1($pdo,$live,'education')['allowed']
            &&vp3_specialist_runtime_access_v1($pdo,$live,$family)['allowed'];
    }
    require_once __DIR__.'/agent-initiative-learning-v1.php';
    return vp3_learning_automatic_current_v1($pdo,$live,$aid,$trial,$material);
}

/** The saved message invites participation. Keep assessment and source data out of history. */
function vp3_learning_post_v1(PDO $pdo,array $user,array $policy,array &$trial): bool
{
    $cid=(int)$policy['conversation_id'];$uid=(int)$user['id'];$aid=vp3_initiative_binding_agent_v1($policy);
    if(!$pdo->inTransaction()||isset($trial['message_id'])||$trial['expires']<=time()
        ||!has_permission('chat.access',$user)||vp3_initiative_report_gate_v1($pdo,$user,$cid,$aid)!=='ready'
        ||!vp3_agent_chat_conversation_v380($pdo,$cid,$uid,$aid>0?['id'=>$aid]:null,true))return false;
    $mode=vp3_learning_mode_v1($trial['activity']);
    $intro=match($trial['activity']['kind']){
        'snippet'=>'I built a little calculator for you. Try changing an input to see how the result changes.',
        'visual'=>'I made a visual study for you. Which direction would you take it?',
        'lab'=>'I put a few options side by side for you to compare. Try changing what matters most.',
        'story'=>'I made a short scenario for you. Pick a path and see what happens.'
    };
    $context=['source'=>'agent_curiosity_activity','learning_activity_v1'=>['presentation'=>$mode]];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
        VALUES (?,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")->execute([$cid,$intro,json_encode($context,JSON_THROW_ON_ERROR)]);
    $trial['message_id']=(int)$pdo->lastInsertId();
    require_once __DIR__.'/cloud-alert-wake-v1.php';
    require_once __DIR__.'/owner-alert-events-v3.php';
    vp3_owner_alert_event_v3($pdo,$uid,'agent_post',(string)$trial['message_id']);
    vp3_cloud_alert_wake_v1($pdo);
    $trial['presentation']=$mode;
    $pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$cid,$uid]);
    return true;
}

/** Recover unposted activities from delivery-disabled workers or the previous release. */
function vp3_learning_pending_v1(PDO $pdo,array $user,array $policy): bool
{
    $pending=static fn($body)=>empty($body['paused'])&&empty($body['trial']['message_id'])&&($body['trial']['expires']??0)>time();
    $state=vp3_discovery_read_v1($pdo,$user,$policy);
    if(!$state)return false;
    if(!$pending($state['body'])){
        require_once __DIR__.'/agent-personal-feed-v1.php';
        if(vp3_personal_pending_v1($pdo,$user,$policy,$state))return true;
        if(!empty($state['body']['paused']))return false;
        try{
            require_once __DIR__.'/agent-discovery-learning-v1.php';
            if(vp3_monitor_pending_v1($pdo,$user,$policy))return true;
            require_once __DIR__.'/agent-discovery-improvements-v1.php';
            return vp3_improve_pending_v1($pdo,$user,$policy);
        }catch(Throwable $error){
            error_log('Specialist review unavailable ['.get_class($error).'].');
            return false;
        }
    }
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy,$pending){
        vp3_initiative_owner_lock_v1($pdo,$user);
        $aid=vp3_initiative_binding_agent_v1($policy);
        if(vp3_initiative_policy_v1($user,$aid)!==$policy)return false;
        $live=vp3_initiative_access_v1($pdo,$user,$policy);
        $row=vp3_discovery_read_v1($pdo,$live,$policy,true);
        if(!$pending($row['body']??[]))return false;
        if(!vp3_learning_current_v1($pdo,$live,$aid,$row['body']['trial'])){
            // Hold a source that may recover. An expired authorization period can never be resumed.
            $trial=$row['body']['trial'];
            if(isset($trial['access'],$trial['run'])){
                $stamp=vp3_learning_permissions_v1(vp3_learning_roster_v1($pdo,$live),array_column($trial['basis'],'from'));
                $revoked=!hash_equals($trial['access'],$stamp);
                $changed=false;
                foreach($row['body']['reviews']??[] as $i=>$review){
                    if($review['run']!==$trial['run'])continue;
                    $reason=$revoked?'access_changed':'unverified_sources';
                    if($reason===$review['state'])break;
                    $row['body']['reviews'][$i]['state']=$reason;
                    $changed=true;
                    break;
                }
                if($revoked){
                    unset($row['body']['trial'],$row['body']['next_at']);
                    vp3_discovery_store_v1($pdo,$live,$policy,$row['revision'],$row['body']);
                }elseif($changed)vp3_learning_log_only_v1($pdo,$live,$policy,$row);
            }
            return false;
        }
        if(!vp3_learning_post_v1($pdo,$live,$policy,$row['body']['trial']))return false;
        $trial=$row['body']['trial'];
        foreach($row['body']['reviews']??[] as $i=>$review){
            if($review['run']!==($trial['run']??0))continue;
            $row['body']['reviews'][$i]=array_replace($review,['state'=>'posted','message_id'=>$trial['message_id'],
                'presentation'=>$trial['presentation'],'at'=>time()]);
            break;
        }
        vp3_discovery_store_v1($pdo,$live,$policy,$row['revision'],$row['body']);
        return true;
    });
}
