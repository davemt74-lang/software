<?php
declare(strict_types=1);

/** Stonefellow v121/v125 — provider streaming for live voice conversation. */

function ai_v121_stream_provider(
    string $provider,
    string $model,
    array $payload,
    callable $onDelta,
    int $timeout = 75,
    ?string $credentialOverride = null
): array {
    if (!function_exists('curl_init')) return ['ok'=>false,'answer'=>'','error'=>'AI transport is unavailable.'];

    $apiKey=$credentialOverride!==null?$credentialOverride:ai_provider_api_key($provider);
    if ($apiKey==='') return ['ok'=>false,'answer'=>'','error'=>'AI provider credentials are unavailable.'];

    if ($provider==='openai') {
        $endpoint='https://api.openai.com/v1/responses';
        $headers=['Authorization: Bearer '.$apiKey,'Content-Type: application/json','Accept: text/event-stream','Accept-Encoding: identity'];
    } elseif ($provider==='anthropic') {
        $endpoint='https://api.anthropic.com/v1/messages';
        $headers=['x-api-key: '.$apiKey,'anthropic-version: 2023-06-01','Content-Type: application/json','Accept: text/event-stream','Accept-Encoding: identity'];
    } else {
        return ['ok'=>false,'answer'=>'','error'=>'Streaming is unavailable for this provider.'];
    }

    $payload['stream']=true;
    if ($provider === 'anthropic') $payload = ai_haiku55_request($payload);
    $encoded=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if(!is_string($encoded))return ['ok'=>false,'answer'=>'','error'=>'Could not encode the AI request.'];

    $answer='';$lineBuffer='';$eventData=[];$usage=[];
    $providerError='';$sawTerminal=false;$incomplete=false;$errorBody='';

    $processEvent=static function() use ($provider,$onDelta,&$answer,&$eventData,&$usage,&$providerError,&$sawTerminal,&$incomplete): void {
        if(!$eventData)return;
        $raw=implode("\n",$eventData);$eventData=[];
        if($raw===''||$raw==='[DONE]')return;
        $data=json_decode($raw,true);if(!is_array($data))return;
        $type=(string)($data['type']??'');$delta='';

        if($provider==='openai'){
            if($type==='response.output_text.delta'&&is_string($data['delta']??null))$delta=(string)$data['delta'];
            if(in_array($type,['response.completed','response.incomplete','response.failed'],true)){
                $sawTerminal=true;$u=is_array($data['response']['usage']??null)?$data['response']['usage']:[];
                foreach(['input_tokens','output_tokens'] as $key)if(isset($u[$key]))$usage[$key]=$u[$key];
                $incomplete=$type==='response.incomplete';
                if($type==='response.failed')$providerError='OpenAI streaming error.';
            }
            if($type==='error')$providerError=(string)($data['error']['message']??$data['message']??'OpenAI streaming error.');
        }else{
            if($type==='content_block_delta'&&($data['delta']['type']??'')==='text_delta'&&is_string($data['delta']['text']??null))$delta=(string)$data['delta']['text'];
            if($type==='message_start'){
                $u=is_array($data['message']['usage']??null)?$data['message']['usage']:[];
                if(isset($u['input_tokens']))$usage['input_tokens']=$u['input_tokens'];
            }
            if($type==='message_delta'){
                $u=is_array($data['usage']??null)?$data['usage']:[];
                if(isset($u['output_tokens']))$usage['output_tokens']=$u['output_tokens'];
                if(($data['delta']['stop_reason']??'')==='max_tokens')$incomplete=true;
            }
            if($type==='message_stop')$sawTerminal=true;
            if($type==='error')$providerError=(string)($data['error']['message']??$data['message']??'Anthropic streaming error.');
        }

        if($delta!==''){
            $answer.=$delta;
            ($GLOBALS['vp3_conversation_trace_v1']??null)?->firstToken();
            $onDelta($delta);
        }
    };

    $curl=curl_init($endpoint);$started=microtime(true);
    curl_setopt_array($curl,[
        CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>6,
        CURLOPT_TIMEOUT=>max(10,min(120,$timeout)),CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_POSTFIELDS=>$encoded,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_BUFFERSIZE=>4096,
        CURLOPT_WRITEFUNCTION=>static function($curl,string $chunk) use (&$errorBody,&$lineBuffer,&$eventData,$processEvent): int {
            if(connection_aborted())return 0;
            if((int)curl_getinfo($curl,CURLINFO_HTTP_CODE)>=400){
                if($errorBody!==null){
                    $errorBody=strlen($errorBody)+strlen($chunk)<=4096?$errorBody.$chunk:null;
                }
                return strlen($chunk);
            }
            $lineBuffer.=$chunk;
            while(($pos=strpos($lineBuffer,"\n"))!==false){
                $line=rtrim(substr($lineBuffer,0,$pos),"\r");$lineBuffer=substr($lineBuffer,$pos+1);
                if($line===''){$processEvent();continue;}
                if(str_starts_with($line,'data:'))$eventData[]=ltrim(substr($line,5));
            }
            return strlen($chunk);
        }
    ]);
    if(defined('CURLOPT_PROTOCOLS')&&defined('CURLPROTO_HTTPS'))curl_setopt($curl,CURLOPT_PROTOCOLS,CURLPROTO_HTTPS);
    if(defined('CURLOPT_HTTP_VERSION')&&defined('CURL_HTTP_VERSION_2TLS'))curl_setopt($curl,CURLOPT_HTTP_VERSION,CURL_HTTP_VERSION_2TLS);
    if(defined('CURLOPT_TCP_KEEPALIVE'))curl_setopt($curl,CURLOPT_TCP_KEEPALIVE,1);
    if(defined('CURLOPT_TCP_NODELAY'))curl_setopt($curl,CURLOPT_TCP_NODELAY,1);

    $result=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);$error=curl_error($curl);curl_close($curl);
    if(trim($lineBuffer)!==''){
        $line=rtrim($lineBuffer,"\r\n");if(str_starts_with($line,'data:'))$eventData[]=ltrim(substr($line,5));
    }
    $processEvent();
    if(is_int($usage['input_tokens']??null)&&is_int($usage['output_tokens']??null)
        &&$usage['input_tokens']>=0&&$usage['output_tokens']>=0){
        $usage['total_tokens']=$usage['input_tokens']+$usage['output_tokens'];
    }
    $duration=(int)round((microtime(true)-$started)*1000);

    // HTTP errors usually carry ordinary JSON, outside the SSE parser.
    // A disconnect, a truncated envelope, or reported usage is never free proof.
    $envelope=is_string($errorBody)&&$status>=400?json_decode($errorBody,true,16):null;
    $uncertain=$result===false||($status>=400&&!is_array($envelope));
    $reported=$envelope['usage']??$envelope['response']['usage']??null;
    if($reported!==null){
        $uncertain=true;
        if(is_array($reported))$usage=array_intersect_key($reported,array_flip(['input_tokens','output_tokens','total_tokens']));
    }
    if($provider==='anthropic'&&!$uncertain&&ai_anthropic_credit_rejection_v1($status,$envelope)){
        return ['ok'=>false,'answer'=>'','error'=>'Anthropic reported that the API credit balance for this key is too low.',
            'failure_code'=>'anthropic_credit_balance_low','status'=>$status,'duration_ms'=>$duration,'usage'=>[],'terminal'=>false];
    }
    if($result===false||$status<200||$status>=300||$providerError!==''){
        error_log('Stonefellow v121 stream '.$provider.' status='.$status.' error='.mb_strimwidth($providerError!==''?$providerError:$error,0,300,'…'));
        return ['ok'=>false,'answer'=>trim($answer),'partial'=>$answer!=='','error'=>$providerError!==''?$providerError:'The AI streaming connection failed.','status'=>$status,'duration_ms'=>$duration,'usage'=>$usage,'terminal'=>$sawTerminal||$reported!==null,'stop_service_fallback'=>$uncertain];
    }
    $answer=trim($answer);
    if($answer==='')return ['ok'=>false,'answer'=>'','error'=>'The AI provider returned an empty response.','status'=>$status,'duration_ms'=>$duration,'usage'=>$usage,'terminal'=>$sawTerminal];
    if(!$sawTerminal||$incomplete)return ['ok'=>false,'answer'=>$answer,'partial'=>true,'status'=>$status,'duration_ms'=>$duration,'usage'=>$usage,'terminal'=>$sawTerminal];
    return ['ok'=>true,'answer'=>$answer,'status'=>$status,'duration_ms'=>$duration,'usage'=>$usage,'terminal'=>$sawTerminal];
}

function ai_v125_retryable_stream_result(mixed $result,?Throwable $error,int $attempt): bool
{
    if(connection_aborted())return false;
    if($error)return $attempt<2;
    if(!is_array($result)||!empty($result['ok'])||!empty($result['partial'])||!empty($result['stop_service_fallback']))return false;
    $status=(int)($result['status']??0);
    return $attempt<2&&($status===0||in_array($status,[408,425,429],true)||$status>=500);
}

function ai_v121_stream_chat_response(
    string $query,
    array $history,
    array $context,
    array $user,
    callable $onDelta,
    array $serviceContext = []
): array {
    if(function_exists('chat_response_context'))$context=chat_response_context($query,$context);
    $policy=null;$meter=null;
    if($serviceContext){
        try{[$policy,$meter]=ai_v100_service_setup($user,'chat','stream',$serviceContext);}
        catch(Throwable $error){return ai_v100_service_budget_failure($error)+['answer'=>''];}
    }
    if($policy!==null&&empty($policy['enabled'])){
        return ai_v100_service_failure('This AI service is unavailable under your current account policy.','service_disabled')+['answer'=>''];
    }
    $explicit=!empty($policy['configured']);
    $connection=function_exists('db')?db():null;
    $pdo=$connection instanceof PDO?$connection:null;
    $complexity=ai_v100_complexity($query,$context);
    try{
        $auto=$policy!==null?vp3_auto_cloud_plan_v1($pdo,$user,$policy,$serviceContext,$serviceContext['complexity']??$complexity):null;
        $own=$auto===null?ai_cloud_account_route($pdo,$user,$explicit):['route'=>$auto['funding']];
    }
    catch(Throwable $error){return ai_v100_service_budget_failure($error)+['answer'=>''];}
    if(($own['route']??'system')==='unavailable')
        return ['ok'=>false,'provider'=>'own_key','answer'=>'','error'=>'Saved personal provider credentials are unavailable.'];
    $isOwn=($own['route']??'system')==='own_key';
    if($isOwn&&function_exists('subscription_has_entitlement')&&!subscription_has_entitlement($user,'main_ai.access'))
        return ['ok'=>false,'provider'=>'own_key','answer'=>'','error'=>'AI access is not included for this account.'];
    if($auto!==null&&!$auto['targets'])return vp3_auto_cloud_failure_v1($auto)+['answer'=>''];
    $resolveTarget=$explicit||$auto!==null;
    $provider=$auto['targets'][0]['provider']??($isOwn&&!$explicit?(string)$own['provider']:ai_active_provider());
    try{ai_v100_rate_limit('chat',$user);}catch(Throwable $e){return ['ok'=>false,'provider'=>$provider,'answer'=>'','error'=>ai_v100_safe_exception($e)];}
    if($provider==='local'&&!$resolveTarget)return ['ok'=>false,'provider'=>'local','answer'=>'','error'=>'Local retrieval mode is active.'];
    if(!$isOwn&&!$resolveTarget){
        $configurationFailure=ai_provider_configuration_failure($provider);
        if($configurationFailure!==null)return $configurationFailure+['answer'=>''];
    }

    $budget=$complexity==='deep'?3200:($complexity==='complex'?2200:1400);
    $current=ai_v100_current_message($query,$context);
    $models=$resolveTarget?[]:($isOwn?[(string)$own['model']]:ai_v100_model_candidates($provider,$complexity));
    $last=['ok'=>false,'provider'=>$provider,'answer'=>'','error'=>'No allowed provider and model are available for this AI service.'];

    $targets=$auto['targets']??($policy===null
        ?array_map(static fn(string $model):array=>['provider'=>$provider,'model'=>$model],$models)
        :ai_v100_service_targets($policy,$own['route'],$provider,$models));
    $rejectedProviders=[];$retry=false;
    foreach($targets as $target){
        $provider=$target['provider'];$model=$target['model'];
        if(isset($rejectedProviders[$provider]))continue;
        if($retry&&!vp3_auto_cloud_can_switch_v1($pdo,$user,$serviceContext,$target,$serviceContext['complexity']??$complexity)){
            $last=ai_v100_service_failure('The authorized AI route changed. Please retry.','service_route_unavailable')+['answer'=>''];
            break;
        }
        $candidateOwn=$isOwn?$own:null;
        if($resolveTarget){
            $credential=ai_v100_service_target_credential($target,$user,$pdo);
            if(isset($credential['failure'])){
                $last=$credential['failure']+['answer'=>'','provider'=>$provider];
                if($isOwn)$last['compute_source']='user_provider';
                continue;
            }
            $candidateOwn=$credential['own'];
        }
        if($provider==='openai'){
            $input=ai_history_messages($history);$input[]=['role'=>'user','content'=>$current];
            $payload=['model'=>$model,'instructions'=>ai_system_prompt($context,$user),'input'=>$input,'max_output_tokens'=>$budget];
        }else{
            $messages=ai_history_messages($history);$messages[]=['role'=>'user','content'=>$current];
            $payload=['model'=>$model,'max_tokens'=>$budget,'system'=>ai_system_prompt($context,$user),'messages'=>$messages];
        }

        $quota=['reservation_id'=>0,'max_output_tokens'=>$budget,'unlimited'=>true];
        if(!$meter?->active&&$candidateOwn===null&&function_exists('subscription_ai_preflight')){
            $encodedForEstimate=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            $estimatedInput=function_exists('subscription_estimate_tokens_from_chars')
                ? subscription_estimate_tokens_from_chars(is_string($encodedForEstimate)?mb_strlen($encodedForEstimate):mb_strlen($current))
                : max(1,(int)ceil(mb_strlen($current)/3.5));
            try{
                $quota=subscription_ai_preflight($user,'chat',$estimatedInput,$budget);
            }catch(Throwable $e){
                return ['ok'=>false,'provider'=>$provider,'answer'=>'','error'=>ai_v100_safe_exception($e),'quota_exhausted'=>true];
            }
            $budgetForCall=max(64,(int)($quota['max_output_tokens']??$budget));
            if($provider==='openai')$payload['max_output_tokens']=$budgetForCall;else $payload['max_tokens']=$budgetForCall;
        }

        $service='ai-stream-'.$provider.'-'.$model;
        $call=static function(int $attempt)use($provider,$model,$payload,$onDelta,$complexity,$candidateOwn,$meter,$target,$user,$serviceContext,$auto,$pdo):array{
            $ticket=[];
            $credential=$candidateOwn!==null?(string)$candidateOwn['api_key']:null;
            $outputField=$provider==='openai'?'max_output_tokens':'max_tokens';
            if($meter!==null){
                if(connection_aborted())return ai_v100_service_failure('The stream was interrupted.','stream_interrupted');
                try{
                    if(!$meter->personal_key_is_current($target,$credential)){
                        return ai_v100_service_failure('The personal provider credential changed. Check your AI provider settings.','personal_route_unavailable');
                    }
                    $ticket=$meter->begin($target,$payload,$outputField);
                }catch(Throwable $error){return ai_v100_service_budget_failure($error);}
                $payload[$outputField]=min($payload[$outputField],(int)($ticket['max_output_tokens']??$payload[$outputField]));
            }
            // Keep the observed fingerprint tied to the exact key dispatched.
            if($credential===null)$credential=ai_provider_api_key($provider);
            $startedAtMicros=(int)(microtime(true)*1000000);
            try{
                ($GLOBALS['vp3_conversation_trace_v1']??null)?->begin('provider',['provider'=>$provider,'model'=>$model]);
                $row=ai_v121_stream_provider($provider,$model,$payload,$onDelta,$complexity==='deep'?95:70,$credential);
                ($GLOBALS['vp3_conversation_trace_v1']??null)?->providerEnd($row);
            }catch(Throwable $error){
                ($GLOBALS['vp3_conversation_trace_v1']??null)?->providerEnd(null);
                if(!$meter?->active)throw $error;
                try{$meter->finish($ticket,[],'unknown');}
                catch(Throwable $failure){return ai_v100_service_budget_failure($failure);}
                return ai_v100_service_failure('The provider attempt could not be confirmed.','provider_attempt_unconfirmed');
            }
            $row['attempts']=$attempt;
            if($meter?->active){
                $usage=$row['usage']??[];
                $status=(int)($row['status']??0);
                $known=!empty($row['terminal'])&&vp3_ai_service_usage_tokens_v1($usage)!==null;
                $rejected=in_array($status,[400,401,403,404,422,429],true)&&empty($row['stop_service_fallback'])&&empty($row['partial'])&&!$usage;
                $state=$known?(!empty($row['ok'])?'completed':'failed'):($rejected?'failed':'unknown');
                $details=['latency_ms'=>(int)($row['duration_ms']??0),'confirmed_no_charge'=>$rejected];
                try{$meter->finish($ticket,$known?$usage:[],$state,$details);}
                catch(Throwable $failure){return array_replace($row,ai_v100_service_budget_failure($failure));}
                if(!$rejected)$row['stop_service_fallback']=true;
            }
            if($auto!==null){
                vp3_auto_cloud_observe_v1($pdo,$user,$target,$serviceContext['service'],$credential,
                    $row,$startedAtMicros,$provider!==$auto['preferred']);
            }
            if($provider==='anthropic'){
                ai_v100_observe_anthropic_credit_v1($user,$candidateOwn===null?'system':'own_key',$credential,$row,
                    !empty($row['ok']),$startedAtMicros,$serviceContext);
            }
            return $row;
        };
        try{
            if($auto===null&&function_exists('agent_runtime_v125_resilient_call')){
                $result=agent_runtime_v125_resilient_call(
                    $service,
                    $call,
                    'ai_v125_retryable_stream_result',
                    2,
                    160
                );
            }else{
                $result=$call(1);
            }
        }catch(Throwable $e){
            $result=['ok'=>false,'answer'=>'','error'=>ai_v100_safe_exception($e),'status'=>0,'duration_ms'=>0,'usage'=>[],'attempts'=>1,'error_class'=>get_class($e)];
        }
        if(!is_array($result))$result=['ok'=>false,'answer'=>'','error'=>'The AI provider did not return a usable response.','status'=>0,'duration_ms'=>0,'usage'=>[],'attempts'=>1];
        $usage=is_array($result['usage']??null)?$result['usage']:[];
        ai_v100_telemetry([
            'scope'=>'chat','user_id'=>(int)($user['id']??0),'provider'=>$provider,'model'=>$model,'service'=>$service,
            'status'=>!empty($result['ok'])?'success':(!empty($result['partial'])?'partial':'failed'),
            'http_status'=>(int)($result['status']??0),'duration_ms'=>(int)($result['duration_ms']??0),
            'input_chars'=>mb_strlen($current),'output_chars'=>mb_strlen((string)($result['answer']??'')),'complexity'=>$complexity,
            'attempts'=>(int)($result['attempts']??1),'error_class'=>(string)($result['error_class']??'')
        ]+$usage);

        if(!$meter?->active&&$candidateOwn===null&&function_exists('subscription_ai_commit_usage')){
            $total=max(0,(int)($usage['total_tokens']??((int)($usage['input_tokens']??0)+(int)($usage['output_tokens']??0))));
            if($total>0){
                $requestKey='stream:'.(function_exists('agent_runtime_v125_trace_id')?(string)agent_runtime_v125_trace_id():bin2hex(random_bytes(8))).':'.$model.':'.(int)($result['attempts']??1);
                subscription_ai_commit_usage((int)($quota['reservation_id']??0),$user,'chat',$provider,$model,$usage,$requestKey);
            }elseif(function_exists('subscription_ai_release_reservation')){
                subscription_ai_release_reservation((int)($quota['reservation_id']??0));
            }
        }

        if($candidateOwn!==null){$result['compute_source']='user_provider';$result['system_tokens_charged']=false;}
        $result['provider']=$provider;$result['model']=$model;$result['complexity']=$complexity;$result['trace_id']=function_exists('agent_runtime_v125_trace_id')?agent_runtime_v125_trace_id():'';
        if(!empty($result['ok'])||!empty($result['partial'])||!empty($result['stop_service_fallback']))return $meter?->attach($result)??$result;
        if($auto!==null){
            if(!vp3_auto_cloud_retry_v1($result))return $meter?->attach($result)??$result;
            if($isOwn&&!$meter->personal_key_is_current($target,$candidateOwn['api_key'])){
                return $meter->attach(ai_v100_service_failure('The personal provider credential changed. Check your AI provider settings.','personal_route_unavailable')+['answer'=>'']);
            }
            $retry=true;
            if(($result['status']??0)!==404)$rejectedProviders[$provider]=true;
        }
        $last=$result;
    }
    return $meter?->attach($last)??$last;
}
