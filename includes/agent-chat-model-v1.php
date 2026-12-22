<?php
declare(strict_types=1);
require_once __DIR__.'/ai-service-policy-v1.php';
require_once __DIR__.'/homeserver-model-inventory-v1.php';

/** List the account's authorized conversation routes, never the coding catalog. */
function vp3_chat_cloud_choices_v1(PDO $pdo,array $user,array $policy):array
{
    if(empty($policy['enabled'])||$policy['service']!=='conversation'
        ||!subscription_has_entitlement($user,'main_ai.access'))return [];
    $funding=ai_cloud_account_route($pdo,$user,true)['route']??'unavailable';
    if(!in_array($funding,['own_key','system'],true))return [];
    $out=[];
    foreach(vp3_ai_service_models_v1($pdo,'conversation') as $provider=>$models){
        if(!$models||isset(ai_v100_service_target_credential(['provider'=>$provider,'model'=>'','funding'=>$funding],$user,$pdo)['failure']))continue;
        foreach($models as $id=>$name){
            $target=['provider'=>$provider,'model'=>(string)$id];
            if(!vp3_ai_service_target_allowed_v1($policy,$target))continue;
            if(!empty($policy['configured'])&&!in_array($target,[$policy['primary'],$policy['fallback']],true))continue;
            $out[]=$target+['funding'=>$funding,'label'=>(string)$name];
        }
    }
    return $out;
}

/** Revalidate on planning AND provider setup. Preserve policy limits, meter and funding. */
function vp3_chat_cloud_pin_v1(PDO $pdo,array $user,array $policy,array $pin):array
{
    foreach(vp3_chat_cloud_choices_v1($pdo,$user,$policy) as $option){
        if($option['provider']===($pin['provider']??null)&&$option['model']===($pin['model']??null)
            &&$option['funding']===($pin['funding']??null)){
            $policy['configured']=true;
            $policy['primary']=['provider'=>$option['provider'],'model'=>$option['model']];
            $policy['fallback']=null;
            return $policy;
        }
    }
    throw new RuntimeException('This Cloud model is unavailable. Choose another Agent Chat model.',409);
}

/** Selected routes only apply to a private interactive reply, never to a worker or participant. */
function vp3_chat_choice_v1(PDO $pdo,array $user,int $agent,mixed $choice,?array $actor):array
{
    $owner=(int)$user['id'];
    if(!is_array($choice)||($choice['owner']??null)!==$owner||($choice['agent']??null)!==$agent||$actor!==null
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        ||!has_permission('account.access',$user)||!has_permission('chat.access',$user)){
        throw new RuntimeException('Reopen Agent Chat to choose a model for this account.',403);
    }
    $route=$choice['route']??null;
    if($route==='vp3_cloud'&&count($choice)===6&&isset($choice['model'],$choice['provider'],$choice['funding'])){
        $pin=array_intersect_key($choice,array_flip(['model','provider','funding']));
        vp3_chat_cloud_pin_v1($pdo,$user,vp3_ai_service_policy_v1($pdo,$user,'conversation'),$pin);
        return ['chat_route_v1'=>'vp3_cloud','chat_target_v1'=>$pin];
    }
    if($route==='homeserver'&&count($choice)===5&&isset($choice['proof'],$choice['model'])){
        vp3_chat_verify_local_v1($owner,homeserver_https_v1300_session($owner),$choice['model'],$choice['proof']);
        if(!homeserver_agent_v025_supported($owner))throw new RuntimeException('Update HomeServer to select an installed model.',409);
        return ['chat_route_v1'=>'homeserver_only','chat_local_v1'=>['model'=>$choice['model'],'proof'=>$choice['proof']]];
    }
    throw new RuntimeException('Choose an available Agent Chat model.',422);
}
