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

function vp3_learning_current_v1(PDO $pdo,array $live,int $aid,array $trial): bool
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
    $coverage=[];
    $verified=vp3_initiative_evidence_v1($pdo,$live,new DateTimeImmutable('now',new DateTimeZone('UTC')),
        false,[],$coverage,array_keys($basis),$aid,false);
    foreach($basis as $ref=>$link)if(($verified[$ref]['revision']??null)!==$link['revision'])return false;
    return true;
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
    $trial['presentation']=$mode;
    $pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$cid,$uid]);
    return true;
}

/** Recover unposted activities from delivery-disabled workers or the previous release. */
function vp3_learning_pending_v1(PDO $pdo,array $user,array $policy): bool
{
    $pending=static fn($body)=>empty($body['paused'])&&empty($body['trial']['message_id'])&&($body['trial']['expires']??0)>time();
    if(!$pending(vp3_discovery_read_v1($pdo,$user,$policy)['body']??[]))return false;
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy,$pending){
        vp3_initiative_owner_lock_v1($pdo,$user);
        $aid=vp3_initiative_binding_agent_v1($policy);
        if(vp3_initiative_policy_v1($user,$aid)!==$policy)return false;
        $live=vp3_initiative_access_v1($pdo,$user,$policy);
        $row=vp3_discovery_read_v1($pdo,$live,$policy,true);
        if(!$pending($row['body']??[])||!vp3_learning_current_v1($pdo,$live,$aid,$row['body']['trial'])
            ||!vp3_learning_post_v1($pdo,$live,$policy,$row['body']['trial']))return false;
        vp3_discovery_store_v1($pdo,$live,$policy,$row['revision'],$row['body']);
        return true;
    });
}
