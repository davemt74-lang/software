<?php
declare(strict_types=1);
require_once __DIR__.'/homeserver-model-inventory-v1.php';

/** An exact request never authorizes a different provider, model or charge. */
function homeserver_executor_r7_request(mixed $choice): array
{
    if(!is_array($choice)||count($choice)!==2||($choice['provider']??null)!=='ollama'
        ||!array_key_exists('model',$choice)||($choice['model']!==null&&(
            !vp3_homeserver_model_id_v1($choice['model'])||preg_match('~(?:^|[.:/_-])cloud(?:$|[.:/_-])~iD',$choice['model'])))){
        throw new RuntimeException('Requested HomeServer model is unavailable.',409);
    }
    return ['provider'=>'ollama','model'=>$choice['model']];
}

/** Copy only the bounded, verified usage receipt. Never persist private output. */
function homeserver_executor_r7_receipt(array $result,array $request): array
{
    $request=homeserver_executor_r7_request($request);
    $model=$result['model']??null;
    $actual=homeserver_executor_r7_request(['provider'=>$result['provider']??null,'model'=>$model]);
    $usage=$result['usage']??null;
    if($actual['model']===null||($request['model']!==null&&$model!==$request['model'])
        ||($result['requested_model']??null)!==$model||($result['requested_provider']??null)!=='ollama'
        ||($result['fallback']??null)!==false||($result['cloud_tokens_debited']??null)!==0
        ||($result['compute_source']??null)!=='homeserver_local'||!is_array($usage)){
        throw new RuntimeException('HomeServer did not verify local execution.',409);
    }
    $safe=[];
    foreach(['prompt_tokens','completion_tokens','total_tokens'] as $field){
        if(!is_int($usage[$field]??null)||$usage[$field]<0||$usage[$field]>4294967295)
            throw new RuntimeException('HomeServer usage could not be verified.',409);
        $safe[$field]=$usage[$field];
    }
    if($safe['total_tokens']!==$safe['prompt_tokens']+$safe['completion_tokens'])
        throw new RuntimeException('HomeServer usage could not be verified.',409);
    return $actual+['requested_provider'=>'ollama','requested_model'=>$model,'compute_source'=>'homeserver_local',
        'fallback'=>false,'cloud_tokens_debited'=>0,'usage'=>$safe];
}
