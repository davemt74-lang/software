<?php
declare(strict_types=1);

namespace ProviderRegression;

// Load production functions in a namespace solely to replace outbound HTTP.
// Credential encryption, configuration, request construction and SSE parsing
// are the actual application code; no real provider call is made.
$root=sys_get_temp_dir().'/vp3-provider-'.bin2hex(random_bytes(6));
\define('STONEFELLOW_ROOT',$root);
$settings=[];$requests=[];$replyStatus=200;$checks=0;$wrongTestReply=false;$streamReplyStatus=null;$providerStatuses=[];$preflightCalls=0;$onProviderRequest=null;
$codingReply=null;$packageDebits=[];
$errorEnvelope=null;$creditObservations=[];$participantScope=null;
$signedIn=true;
function current_user(): ?array {return $GLOBALS['signedIn']?['id'=>7]:null;}
function vp3_participant_scope_v1(): ?array {return $GLOBALS['participantScope'];}
function vp3_anthropic_credit_observe_v1(\PDO $pdo,array $user,string $funding,string $fingerprint,bool $exhausted,int $startedAtMicros): void
{
    if($pdo->inTransaction()||(int)$pdo->query("SELECT COUNT(*) FROM ai_execution_ledger WHERE service_status='pending'")->fetchColumn()>0){
        throw new \LogicException('Credit observation requires the settled physical attempt.');
    }
    $GLOBALS['creditObservations'][]=[$user['id'],$funding,$fingerprint,$exhausted,$startedAtMicros];
}
function db(): \PDO {
    static $pdo;
    if($pdo instanceof \PDO)return $pdo;
    $pdo=new \PDO('sqlite::memory:',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
    // Actual empty SQL inventories let production prove that no encrypted
    // Profile call settings/snapshots exist before creating the fixture key.
    $pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE profile_calls_pa3c(id INTEGER PRIMARY KEY,provider_snapshot TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE user_llm_preferences(user_id INT PRIMARY KEY,route TEXT,provider TEXT);
        CREATE TABLE user_llm_credentials(user_id INT,provider TEXT,encrypted_key TEXT,model TEXT,PRIMARY KEY(user_id,provider))');
    return $pdo;
}
function fixture_funding(string $route='system',string $provider=''): void
{
    db()->prepare('INSERT OR REPLACE INTO user_llm_preferences VALUES (7,?,?)')->execute([$route,$provider]);
}
function fixture_key(string $provider,string $model,string $key): void
{
    db()->prepare('INSERT OR REPLACE INTO user_llm_credentials VALUES (7,?,?,?)')->execute([$provider,ai_encrypt_secret($key),$model]);
}
function subscription_ai_preflight(?array $user,string $scope,int $input,int $output): array {
    $GLOBALS['preflightCalls']++;
    return ['reservation_id'=>0,'max_output_tokens'=>$output,'unlimited'=>true];
}
function subscription_ai_commit_usage(...$args): void {if(empty($args[1]['is_admin']))$GLOBALS['packageDebits'][]=$args;}
function table_exists(string $table): bool {
    $q=db()->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);return (bool)$q->fetchColumn();
}
function homeserver_agent_v018_last_attempt(): array {return ['failure_class'=>'timeout','latency_ms'=>125];}
// The HTTP double also runs in local/CI PHP builds without the cURL extension.
foreach(['CURLOPT_POST','CURLOPT_RETURNTRANSFER','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_HTTPHEADER','CURLOPT_POSTFIELDS','CURLOPT_FOLLOWLOCATION','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_BUFFERSIZE','CURLOPT_WRITEFUNCTION','CURLINFO_HTTP_CODE','CURLOPT_HEADERFUNCTION','CURLOPT_NOPROGRESS','CURLOPT_XFERINFOFUNCTION'] as $index=>$name){
    if(!\defined($name))\define($name,50000+$index);
}
function check(bool $ok,string $label): void {
    $GLOBALS['checks']++;
    if(!$ok)throw new \RuntimeException($label);
}
function function_exists(string $name): bool {
    return \function_exists(__NAMESPACE__.'\\'.$name)||\function_exists($name);
}
function setting(string $key,mixed $fallback=''): mixed {return $GLOBALS['settings'][$key]??$fallback;}
function save_setting(string $key,string $value): void {$GLOBALS['settings'][$key]=$value;}
function agent_brain_soul(array $user): array {return [];}
function agent_brain_default_soul(): array {return [];}
function agent_brain_tool_prompt(array $user): string {return '';}
function connection_aborted(): int {return 0;}
function curl_init(string $endpoint): object {return (object)['endpoint'=>$endpoint,'options'=>[]];}
function curl_setopt_array(object $handle,array $options): bool {$handle->options=$options;return true;}
function curl_setopt(object $handle,int $key,mixed $value): bool {$handle->options[$key]=$value;return true;}
function curl_getinfo(object $handle,int $key): int {return $handle->status??$GLOBALS['replyStatus'];}
function curl_error(object $handle): string {return '';}
function curl_errno(object $handle): int {return 0;}
function curl_close(object $handle): void {}
function curl_exec(object $handle): string|bool {
    $payload=json_decode($handle->options[CURLOPT_POSTFIELDS],true);
    $GLOBALS['requests'][]=['endpoint'=>$handle->endpoint,'headers'=>$handle->options[CURLOPT_HTTPHEADER],'payload'=>$payload];
    if(is_callable($GLOBALS['onProviderRequest']))($GLOBALS['onProviderRequest'])();
    $provider=str_contains($handle->endpoint,'openai.com')?'openai':'anthropic';
    $handle->status=$GLOBALS['providerStatuses'][$provider]??(!empty($payload['stream'])&&$GLOBALS['streamReplyStatus']!==null?$GLOBALS['streamReplyStatus']:$GLOBALS['replyStatus']);
    if(!empty($GLOBALS['disconnected']))return false;
    if($handle->status!==200){
        $error=json_encode($GLOBALS['errorEnvelope']??['error'=>['message'=>'authentication failed']],JSON_THROW_ON_ERROR);
        if(!empty($payload['stream'])){
            if(!empty($GLOBALS['emitBeforeError'])){
                $handle->status=200;
                ($handle->options[CURLOPT_WRITEFUNCTION])($handle,'data: {"type":"response.output_text.delta","delta":"started"}'."\n\n");
                return false;
            }
            ($handle->options[CURLOPT_WRITEFUNCTION])($handle,substr($error,0,32));
            ($handle->options[CURLOPT_WRITEFUNCTION])($handle,substr($error,32));
            return true;
        }
        return $error;
    }
    if($GLOBALS['codingReply']!==null){
        $decoded=($GLOBALS['codingReply'])($provider);
        if(empty($payload['stream']))return json_encode($decoded);
        if($provider==='openai'){
            $text='';foreach($decoded['output']??[] as $item)foreach($item['content']??[] as $part)if(($part['type']??'')==='output_text')$text.=$part['text'];
            $decoded['id']??='resp_coding_fixture';$decoded['status']??='completed';
            $events=[['type'=>'response.created','response'=>['id'=>$decoded['id']]],['type'=>'response.output_text.delta','delta'=>$text],['type'=>'response.'.$decoded['status'],'response'=>$decoded]];
        }else{
            $text='';foreach($decoded['content']??[] as $part)if(($part['type']??'')==='text')$text.=$part['text'];
            $usage=$decoded['usage']??[];
            $events=[['type'=>'message_start','message'=>['id'=>$decoded['id']??'msg_coding_fixture','usage'=>isset($usage['input_tokens'])?['input_tokens'=>$usage['input_tokens']]:[]]],
                ['type'=>'content_block_start','index'=>0,'content_block'=>['type'=>'text','text'=>'']],
                ['type'=>'content_block_delta','index'=>0,'delta'=>['type'=>'text_delta','text'=>$text]],
                ['type'=>'content_block_stop','index'=>0],['type'=>'message_delta','delta'=>['stop_reason'=>$decoded['stop_reason']??'end_turn'],'usage'=>isset($usage['output_tokens'])?['output_tokens'=>$usage['output_tokens']]:[]],['type'=>'message_stop']];
        }
        foreach($events as $event)if(($handle->options[CURLOPT_WRITEFUNCTION])($handle,'data: '.json_encode($event)."\n\n")===0)return false;
        return true;
    }
    $reply='Hello from the configured provider.';
    if(!$GLOBALS['wrongTestReply']&&preg_match('/VP3 connection test [a-f0-9]{16}/',json_encode($payload),$match))$reply=$match[0];
    $openai=$provider==='openai';
    if(empty($payload['stream']))return json_encode($openai
        ?['output'=>[['content'=>[['type'=>'output_text','text'=>$reply]]]],'usage'=>['input_tokens'=>10,'output_tokens'=>7]]
        :['content'=>[['type'=>'text','text'=>$reply]],'usage'=>['input_tokens'=>10,'output_tokens'=>7]]);
    $events=$openai
        ?[['type'=>'response.output_text.delta','delta'=>$reply],['type'=>'response.completed','response'=>['usage'=>['input_tokens'=>10,'output_tokens'=>7]]]]
        :[['type'=>'message_start','message'=>['usage'=>['input_tokens'=>10]]],['type'=>'content_block_delta','delta'=>['type'=>'text_delta','text'=>$reply]],['type'=>'message_delta','usage'=>['output_tokens'=>7]],['type'=>'message_stop']];
    foreach($events as $event)($handle->options[CURLOPT_WRITEFUNCTION])($handle,'data: '.json_encode($event)."\n\n");
    return true;
}
require_once dirname(__DIR__).'/includes/schema-metadata.php';
foreach(['fitness-client-v1.php','agent-specialist-catalog-v1.php','agent-specialist-management-schema-v1.php','agent-specialist-management-v1.php','agent-specialist-runtime-v1.php',
    'chat-owner-history-v1.php','ai-settings.php','ai-runtime-v100.php','ai-automatic-routing-v1.php','ai-stream-v121.php','recommendations.php','agent-brain-context-v99.php','chat-engine.php','chat-execution-v019.php','cognitive-turn-v2430.php',
    'ai-service-policy-v1.php','ai-service-usage-v1.php','ai-usage-accounting-v032.php','user-llm-v1.php','agent-runtime-routing-v420.php',
    'agent-tool-json-v1.php','coding-canvas-model-v1.php','coding-canvas-commands-v1.php','coding-canvas-checks-contract-v1.php','coding-canvas-response-schema-v1.php','coding-canvas-stream-v1.php','coding-canvas-image-areas-v1.php','coding-canvas-provider-v1.php'] as $file){
    $source=file_get_contents(dirname(__DIR__).'/includes/'.$file);
    $source=preg_replace('/^require_once __DIR__[^\n]*\n/m','',$source);
    $source=str_replace('__DIR__',var_export(dirname(__DIR__).'/includes',true),$source);
    eval('namespace '.__NAMESPACE__.'; use \\Throwable; use \\RuntimeException; use \\LogicException; use \\PDO; use \\PDOException; use \\JsonException; use \\UnexpectedValueException; use \\InvalidArgumentException;'.substr($source,strpos($source,'declare(strict_types=1);')+strlen('declare(strict_types=1);')));
}
try {
    $turnControl=['contract'=>VP3_COGNITIVE_TURN_CONTRACT_V2430,'preferred_turn_type'=>'ask_user','allowed_turn_types'=>['answer','ask_user']];
    $assertTurnPrompt=static function(array $request,string $provider): void {
        $payload=$request['payload'];
        $prompt=$payload[$provider==='openai'?'instructions':'system']??'';
        $messages=$payload[$provider==='openai'?'input':'messages']??[];
        check(str_contains($prompt,'SERVER TURN CONTROL — VP3 v24.30')&&str_contains($prompt,'Preferred turn type: ask_user.')
            &&!str_contains(json_encode($messages),'SERVER TURN CONTROL — VP3 v24.30'),
            $provider.' receives turn control as a system directive separate from user messages');
    };
    foreach(['openai'=>'gpt-5.4-mini','anthropic'=>'claude-haiku-4-5'] as $provider=>$model){
        $settings=[];$requests=[];fixture_funding();
        $key='fixture-'.$provider.'-not-a-real-provider-key';
        $cipher=ai_encrypt_secret($key);
        $settings=['ai_test_requests_per_minute'=>'120','ai_chat_requests_per_minute'=>'120','ai_active_provider'=>$provider,'ai_'.$provider.'_enabled'=>'1','ai_'.$provider.'_model'=>$model,'ai_'.$provider.'_api_key'=>$cipher,
            // An enabled second provider with a saved, unreadable key must not
            // replace the known working connection during upgrade.
            'ai_'.($provider==='openai'?'anthropic':'openai').'_enabled'=>'1',
            'ai_'.($provider==='openai'?'anthropic':'openai').'_api_key'=>'sbx1:invalid'];
        $keyFile=file_get_contents(ai_master_key_file());
        $before=$settings;
        ai_haiku55_upgrade_defaults();
        check(ai_active_provider()===$provider,'Upgrade preserves selected provider');
        check(ai_provider_model($provider)===$model,'Upgrade preserves selected model');
        check(ai_provider_api_key($provider)===$key,'Existing encrypted credential remains readable');
        check(file_get_contents(ai_master_key_file())===$keyFile,'Installation master key unchanged');
        check($settings['ai_'.$provider.'_api_key']===$cipher,'Credential ciphertext unchanged');
        check(ai_provider_configuration_failure($provider)===null,'Configured provider is ready');
        $user=['id'=>7];
        $history=[['role'=>'assistant','message'=>'The server cannot read its saved AI credential. The site administrator needs to restore credential access in AI / API Settings.'],['role'=>'assistant','message'=>"The server can't read its saved AI credential, so I can only send you this fixed message."],['role'=>'assistant','message'=>'Ordinary earlier reply.']];
        $result=ai_generate_chat_response("Hey what's up",$history,[],$user,null,$turnControl);
        check(!empty($result['ok'])&&$result['provider']===$provider&&$result['model']===$model,'Nonstream greeting uses existing provider and model');
        $assertTurnPrompt($requests[0],$provider);
        $text='';$stream=ai_v121_stream_chat_response("Hey what's up",$history,[],$user,static function(string $delta)use(&$text):void{$text.=$delta;});
        check(!empty($stream['ok'])&&$stream['provider']===$provider&&$stream['model']===$model,'Stream greeting uses existing provider and model');
        check($text==='Hello from the configured provider.','Actual SSE parser delivers the answer');
        check(count($requests)===2,'One nonstream and one stream request; no silent provider fallback');
        foreach($requests as $request){
            check($request['payload']['model']===$model,'HTTP request retains model');
            check(in_array(($provider==='openai'?'Authorization: Bearer ':'x-api-key: ').$key,$request['headers'],true),'HTTP request uses original decrypted credential');
            check(str_contains(json_encode($request['payload']),"Hey what's up"),'Latest user question is present in the request');
            $sentHistory=$request['payload'][$provider==='openai'?'input':'messages'];
            check(!str_contains(json_encode($sentHistory),'saved AI credential'),'Actual provider request excludes historical credential-failure notices');
            check(str_contains(json_encode($sentHistory),'Ordinary earlier reply.'),'Actual provider request retains normal conversation history');
        }
        $test=ai_test_provider($provider);
        check(!empty($test['ok'])&&$test['model']===$model,'Admin connection test uses the saved provider and model');
        check(in_array(($provider==='openai'?'Authorization: Bearer ':'x-api-key: ').$key,end($requests)['headers'],true),'Admin connection test sends the saved decrypted key');
        $requests=[];$connection=ai_test_chat_connection($user);
        check(!empty($connection['ok'])&&!empty($connection['text_verified'])&&!empty($connection['stream_verified']),'Cloud Chat test verifies fresh text and voice-stream replies');
        check($connection['provider']===$provider&&$connection['credential_source']==='installation','Cloud Chat test reports the actual system provider and key source');
        check(count($requests)===2,'Cloud Chat test uses one normal text request and one normal voice request');
        $challenges=[];
        foreach($requests as $request){
            check(in_array(($provider==='openai'?'Authorization: Bearer ':'x-api-key: ').$key,$request['headers'],true),'Cloud Chat test uses the same saved key as ordinary Chat');
            check($request['payload']['model']===$model,'Cloud Chat test keeps the selected model');
            preg_match('/VP3 connection test [a-f0-9]{16}/',json_encode($request['payload']),$nonce);$challenges[]=$nonce[0]??'';
        }
        check($challenges[0]!==''&&$challenges[0]!==$challenges[1],'Both response paths must answer distinct fresh challenges');
        check(!str_contains(json_encode($connection),$key),'Test results never expose provider keys');
        $wrongTestReply=true;$badReply=ai_test_chat_connection($user);$wrongTestReply=false;
        check(empty($badReply['ok'])&&!empty($badReply['connected'])&&$badReply['failure_code']==='unexpected_test_reply','A generated reply with the wrong test phrase is distinguished from a connection failure');
        $streamReplyStatus=401;$badStream=ai_test_chat_connection($user);$streamReplyStatus=null;
        check(empty($badStream['ok'])&&!empty($badStream['connected'])&&$badStream['stage']==='voice stream'&&$badStream['status']===401,'A working text connection cannot hide a failed voice-stream authentication');
        fixture_key($provider,$model,'fixture-personal-key');
        fixture_funding('own_key',$provider);$requests=[];
        $personal=ai_test_chat_connection($user);
        check(!empty($personal['ok'])&&$personal['credential_source']==='account','Cloud Chat test follows the account provider selection');
        foreach($requests as $request)check(in_array(($provider==='openai'?'Authorization: Bearer ':'x-api-key: ').'fixture-personal-key',$request['headers'],true),'Personal-key Chat test cannot silently test the system key');
        fixture_funding();
        check(file_get_contents(ai_master_key_file())===$keyFile&&$settings['ai_'.$provider.'_api_key']===$cipher,'Tests preserve the saved key and encryption file');
        $requests=[];$replyStatus=401;
        $failed=ai_generate_chat_response('Hello',[],[],$user);
        check(empty($failed['ok'])&&$failed['status']===401,'Provider authentication rejection is preserved');
        check(str_contains(chat_local_answer('Hello',[],$failed),'rejected this request'),'Authentication rejection has its own safe notice');
        check((ai_test_provider($provider)['status']??0)===401,'Admin connection test preserves provider authentication rejection');
        $connection=ai_test_chat_connection($user);
        check(empty($connection['ok'])&&empty($connection['connected'])&&$connection['status']===401,'Cloud Chat test reports an actual provider rejection without a generated fallback');
        $replyStatus=200;
        $settings['ai_'.$provider.'_enabled']='0';
        $requests=[];
        $failed=ai_generate_chat_response('Hello',[],[],$user);
        check(($failed['failure_code']??'')==='provider_disabled'&&$requests===[],'Disabled provider is identified before HTTP');
        check(str_contains(chat_local_answer('Hello',[],$failed),'disabled on the server'),'Disabled notice is distinct from connection failure');
        check((ai_test_provider($provider)['failure_code']??'')==='provider_disabled','Admin connection test identifies a disabled provider');
        $settings['ai_'.$provider.'_enabled']='1';
        $settings['ai_'.$provider.'_api_key']='';
        check(ai_provider_configuration_failure($provider)['failure_code']==='credential_empty','Missing saved credential is distinct');
        $settings['ai_'.$provider.'_api_key']='unknown:fixture';
        check(ai_provider_configuration_failure($provider)['failure_code']==='credential_unsupported_format','Unreadable credential format is distinct');
        $settings['ai_'.$provider.'_api_key']=$cipher;
        unlink(ai_master_key_file());
        check(ai_provider_configuration_failure($provider)['failure_code']==='credential_missing_key','Missing installation key is distinct');
        check((ai_test_provider($provider)['failure_code']??'')==='credential_missing_key','Admin connection test identifies the missing installation key before HTTP');
        file_put_contents(ai_master_key_file(),$keyFile);
        $settings['ai_'.$provider.'_api_key']=$cipher;
        $settings['ai_active_provider']='local';unset($settings['ai_haiku55_defaults_applied']);
        ai_haiku55_upgrade_defaults();
        check(ai_active_provider()==='local','Explicit local mode also remains selected');
    }
    $pdo=db();
    $pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY);
        INSERT INTO users VALUES (7);
        CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INT,agent_id INT,conversation_id INT,
            trace_id TEXT,source TEXT,provider TEXT,model TEXT,run_id INT,created_at TEXT,cost_rate_source TEXT,
            input_tokens INT,output_tokens INT,total_tokens INT,latency_ms INT,estimated_cost_micros INT,
            cloud_ledger_id INT,cloud_tokens_charged INT,failure_class TEXT)");
    $settings['ai_openai_enabled']=$settings['ai_anthropic_enabled']='1';
    $settings['ai_openai_api_key']=ai_encrypt_secret('fixture-routed-openai');
    $settings['ai_anthropic_api_key']=ai_encrypt_secret('fixture-routed-claude');
    $settings['ai_active_provider']='local';
    $primary=['provider'=>'openai','model'=>'gpt-5.4-mini'];
    $fallback=['provider'=>'anthropic','model'=>'claude-haiku-4-5'];
    vp3_ai_service_save_route_v1($pdo,'conversation',$primary,$fallback);
    $context=['service'=>'conversation','agent_id'=>11,'conversation_id'=>18,'job_key'=>'chat:27'];
    $query='Deep dive and compare the alternatives.';
    $typed=static fn()=>ai_v100_with_service_context($context,static fn()=>ai_generate_chat_response($query,[],[],$user,null,$turnControl));
    $voice=static fn()=>ai_v121_stream_chat_response($query,[],[],$user,static fn(string $delta)=>null,$context);
    $requests=[];
    check(($typed()['failure_code']??'')==='service_usage_unavailable'&&$requests===[],'An explicit route waits for the meter upgrade before dispatch');
    vp3_ai_service_usage_ensure_schema_v1($pdo);
    $typedResult=$typed();$voiceResult=$voice();
    check(!empty($typedResult['ok'])&&!empty($voiceResult['ok'])&&count($requests)===2,'Configured text and SSE routes use actual hosted inference');
    check(array_column(array_column($requests,'payload'),'model')===['gpt-5.4-mini','gpt-5.4-mini'],'A routed model is pinned even for a deep request and a different legacy provider');
    $rows=$pdo->query('SELECT id,agent_id,conversation_id,service_key,service_stage,total_tokens,usage_known FROM ai_execution_ledger ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    check(array_column($rows,'service_stage')===['text','stream']&&array_column($rows,'total_tokens')===[17,17]&&array_column($rows,'usage_known')===[1,1]
        &&array_column($rows,'agent_id')===[11,11]&&array_column($rows,'conversation_id')===[18,18]
        &&[$typedResult['service_attempt_ids'][0],$voiceResult['service_attempt_ids'][0]]===array_column($rows,'id'),
        'Each adapter meters the actual provider attempt once and returns the exact ledger row');

    // A handled tool still uses a provider for interpretation. Its provider
    // attempt and its zero-token tool result are distinct execution records.
    foreach(['cost_currency TEXT','homeserver_state TEXT','fallback_used INT'] as $column)$pdo->exec('ALTER TABLE ai_execution_ledger ADD COLUMN '.$column);
    $plannerContext=['service'=>'conversation','agent_id'=>11,'conversation_id'=>18,'job_key'=>'chat:reminder-fixture'];
    $codingReply=static fn():array=>['output_text'=>'{"operation":"list","view":"today"}',
        'usage'=>['input_tokens'=>100,'output_tokens'=>25,'total_tokens'=>125]];
    $admin=$user+['is_admin'=>true];$priorDebits=count($packageDebits);$priorRows=(int)$pdo->query('SELECT COUNT(*) FROM ai_execution_ledger')->fetchColumn();
    $planner=ai_v100_with_service_context($plannerContext,static fn()=>ai_generate_chat_response(
        'Interpret the reminder command.',[],[],$admin,'main_ai',['surface'=>'tool_json','protocol'=>'vp3.reminder-plan.v1']));
    check(!empty($planner['ok'])&&json_decode($planner['answer'],true)['operation']==='list'
        &&count($packageDebits)===$priorDebits,'The actual hosted reminder interpreter returns its plan without an admin package debit');
    ai_usage_accounting_v032_record($pdo,$admin,11,18,chat_execution_v019_tool());
    $plannerRows=$pdo->query('SELECT source,service_key,service_status,user_id,agent_id,conversation_id,total_tokens,cloud_tokens_charged FROM ai_execution_ledger ORDER BY id DESC LIMIT 2')->fetchAll(\PDO::FETCH_ASSOC);
    check((int)$pdo->query('SELECT COUNT(*) FROM ai_execution_ledger')->fetchColumn()===$priorRows+2
        &&$plannerRows[0]['source']==='vp3_tool'&&(int)$plannerRows[0]['total_tokens']===0
        &&$plannerRows[1]['source']==='vp3_cloud'&&$plannerRows[1]['service_key']==='conversation'
        &&$plannerRows[1]['service_status']==='completed'&&(int)$plannerRows[1]['total_tokens']===125
        &&(int)$plannerRows[1]['cloud_tokens_charged']===0
        &&array_column($plannerRows,'user_id')===[7,7]&&array_column($plannerRows,'agent_id')===[11,11]
        &&array_column($plannerRows,'conversation_id')===[18,18],
        'An admin tool turn records 125 provider tokens and a separate zero-token tool result with the exact owner, Agent and Chat');
    $codingReply=null;
    $previousContext=ai_v100_service_context();
    ai_v100_with_service_context(['service'=>'initiative','job_key'=>'outer-fixture'],static function()use($plannerContext):void{
        check(ai_v100_with_service_context($plannerContext,static fn():string=>'early return')==='early return'
            &&ai_v100_service_context()['job_key']==='outer-fixture','An early return restores the caller service context');
        try{ai_v100_with_service_context($plannerContext,static function():void{throw new \RuntimeException('fixture exception');});}
        catch(\RuntimeException $error){check($error->getMessage()==='fixture exception'
            &&ai_v100_service_context()['job_key']==='outer-fixture','An exception restores the caller service context');}
    });
    check(ai_v100_service_context()===$previousContext,'The outer service context is restored after nested planner work');

    $requests=[];$providerStatuses=['openai'=>401];
    $fallbackResult=$typed();
    check(!empty($fallbackResult['ok'])&&$fallbackResult['provider']==='anthropic'&&count($fallbackResult['service_attempt_ids'])===2,
        'A rejected primary can use the configured fallback with two distinct attempts');
    check(array_column(array_column($requests,'payload'),'model')===['gpt-5.4-mini','claude-haiku-4-5'],'Fallback pins its own configured model');
    $assertTurnPrompt($requests[0],'openai');
    $assertTurnPrompt($requests[1],'anthropic');
    $execution=chat_execution_v019_provider_outcome($user,$fallbackResult+['duration_ms'=>55],true,true);
    check($execution['provider']==='anthropic'&&$execution['model']==='claude-haiku-4-5'&&$execution['fallback_used']
        &&$execution['failure_class']==='timeout'&&$execution['latency_ms']===125
        &&$execution['service_attempt_ids']===$fallbackResult['service_attempt_ids'],
        'The routed reply preserves the failed HomeServer attempt and links the actual provider attempts');
    $direct=chat_execution_v019_provider_outcome($user,array_replace($typedResult,['duration_ms'=>55]));
    check(str_contains(chat_execution_v019_source($direct)['title'],'55 ms provider'),
        'A direct provider response labels provider latency correctly');
    $history=vp3_auto_cloud_status_v1($pdo,7,'conversation');
    check($history['provider']==='anthropic'&&$history['result']==='success'&&$history['switched']
        &&vp3_auto_cloud_status_v1($pdo,8,'conversation')===[]&&!str_contains(json_encode($history),'fixture-'),
        'Only the correct owner sees a successful automatic fallback without credentials');
    $requests=[];
    check($voice()['provider']==='anthropic'&&count($requests)===1,'SSE skips the credential already rejected during typed Chat');
    // Each independent provider fixture starts after the previous cooldown.
    $expire=static fn()=>$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'vp3_route_health_%'");
    $expire();
    $requests=[];$providerStatuses=['openai'=>429];
    $rateFallback=$voice();
    check($rateFallback['ok']&&$rateFallback['provider']==='anthropic'&&count($requests)===2
        &&count($rateFallback['service_attempt_ids'])===2,'A confirmed stream rate limit falls back exactly once');
    $requests=[];
    check($typed()['provider']==='anthropic'&&count($requests)===1,'The typed adapter honors the stream rate limit');
    $expire();
    $requests=[];$providerStatuses=['openai'=>401];$emitBeforeError=true;
    $stream=$voice();$emitBeforeError=false;
    check(!empty($stream['partial'])&&$stream['answer']==='started'&&count($requests)===1,
        'An interrupted stream after the first delta never resends the prompt');
    $requests=[];$errorEnvelope=['usage'=>['input_tokens'=>5,'output_tokens'=>0]];
    $failed=$typed();$errorEnvelope=null;
    check(empty($failed['ok'])&&!empty($failed['stop_service_fallback'])&&count($requests)===1,
        'An error with reported usage cannot be replayed on the other provider');
    $requests=[];$errorEnvelope=['response'=>['usage'=>['input_tokens'=>5,'output_tokens'=>0]]];
    $failed=$voice();$errorEnvelope=null;
    check(empty($failed['ok'])&&!empty($failed['stop_service_fallback'])&&count($requests)===1,
        'Usage in a non-SSE error envelope stops streaming replay');
    $disconnected=true;
    foreach([$typed,$voice] as $respond){
        $requests=[];$failed=$respond();
        check(empty($failed['ok'])&&!empty($failed['stop_service_fallback'])&&count($requests)===1,
            'Disconnect with a 401 header cannot be treated as a settled rejection');
    }
    $disconnected=false;
    $requests=[];$providerStatuses=['openai'=>401,'anthropic'=>401];
    check(empty($voice()['ok'])&&count($requests)===2,'Rejection on both providers stops at two requests');
    $requests=[];
    check(($typed()['failure_code']??'')==='provider_authentication'&&$requests===[],
        'All keys on hold gives a closed authentication result without another request');
    $lastStatus=vp3_auto_cloud_status_v1($pdo,7,'conversation');
    $target=$primary+['funding'=>'system'];
    vp3_auto_cloud_observe_v1($pdo,$user,$target,'conversation','fixture-routed-openai',['ok'=>true],1);
    check(vp3_auto_cloud_status_v1($pdo,7,'conversation')===$lastStatus
        &&($voice()['failure_code']??'')==='provider_authentication'&&$requests===[],
        'A late response from an older tab cannot clear a newer hold or replace the latest receipt');
    $expire();
    $pdo->exec('CREATE TABLE agent_compute_preferences(user_id INTEGER PRIMARY KEY,preference TEXT)');
    foreach([$typed,$voice] as $respond){
        $requests=[];$providerStatuses=['openai'=>401];
        $onProviderRequest=static function()use($pdo):void{
            $pdo->exec("INSERT INTO agent_compute_preferences VALUES(7,'homeserver_only')");
            $GLOBALS['onProviderRequest']=null;
        };
        $stopped=$respond();
        check(empty($stopped['ok'])&&count($requests)===1&&($stopped['failure_code']??'')==='service_route_unavailable',
            'A simultaneous account change to HomeServer-only blocks provider failover');
        $pdo->exec('DELETE FROM agent_compute_preferences');
        $expire();
    }
    vp3_ai_service_save_route_v1($pdo,'initiative',$primary,$fallback);
    $requests=[];$sourceChecks=0;
    $checkSource=static function()use(&$sourceChecks):bool{++$sourceChecks;return false;};
    $guarded=ai_v100_with_service_context(['service'=>'initiative','agent_id'=>11,'background'=>true],
        static fn()=>ai_generate_chat_response('Check source',[],[],$user,'main_ai',['before_automatic_fallback'=>$checkSource]));
    check(empty($guarded['ok'])&&count($requests)===1&&$sourceChecks===1,
        'An expired source grant aborts automatic fallback before the next HTTP request');
    vp3_ai_service_save_route_v1($pdo,'initiative',null,null);
    $expire();
    $requests=[];$providerStatuses=['openai'=>503];
    check(($typed()['failure_code']??'')==='provider_attempt_unconfirmed'&&count($requests)===1,'An unconfirmed paid attempt does not start a second provider request');
    $requests=[];
    check(empty($voice()['ok'])&&count($requests)===1,'An unconfirmed stream does not start another attempt');
    $providerStatuses=[];$requests=[];
    vp3_ai_service_save_rule_v1($pdo,'user',7,'conversation',['daily_tokens'=>1]);
    check(!empty($typed()['quota_exhausted'])&&!empty($voice()['quota_exhausted'])&&$requests===[],'Conversation cap applies before both typed and streaming dispatch');

    vp3_ai_service_save_rule_v1($pdo,'user',7,'conversation',['daily_tokens'=>100_000]);
    $image='data:image/png;base64,'.str_repeat('A',300_000);
    $vision=ai_v100_with_service_context($context,static fn()=>ai_generate_chat_response($query,[],[],$user,null,null,[$image]));
    check(!empty($vision['ok'])&&count($requests)===1&&end($requests)['payload']['input'][0]['content'][1]['image_url']===$image,
        'Metering estimates inline vision separately and preserves the image sent to the provider');

    $customModel='fixture-openai-chat-v1';
    vp3_ai_service_save_model_v1($pdo,'openai',$customModel,'Fixture Chat model',['conversation']);
    $customRoute=['provider'=>'openai','model'=>$customModel];
    vp3_ai_service_save_route_v1($pdo,'conversation',$customRoute,$fallback);
    fixture_key('openai','gpt-5.4-mini','fixture-custom-personal');
    fixture_key('anthropic','claude-haiku-4-5','fixture-claude-personal');
    fixture_funding('own_key','anthropic');
    $requests=[];
    $previousPreflights=$preflightCalls;
    foreach([true,false] as $configured){
        if(!$configured){
            vp3_ai_service_save_route_v1($pdo,'conversation',null,null);
            fixture_key('openai',$customModel,'fixture-custom-personal');
            fixture_funding('own_key','openai');
        }
        $requests=[];
        $textResponse=$typed();$voiceResponse=$voice();
        check(!empty($textResponse['ok'])&&!empty($voiceResponse['ok'])&&count($requests)===2
            &&array_column(array_column($requests,'payload'),'model')===[$customModel,$customModel],
            ($configured?'Configured':'Legacy').' Conversation sends the registered personal model in text and SSE');
        check($textResponse['compute_source']==='user_provider'&&$voiceResponse['compute_source']==='user_provider'
            &&$textResponse['cloud_tokens_charged']===0&&$voiceResponse['cloud_tokens_charged']===0
            &&$preflightCalls===$previousPreflights
            &&in_array('Authorization: Bearer fixture-custom-personal',$requests[0]['headers'],true)
            &&in_array('Authorization: Bearer fixture-custom-personal',$requests[1]['headers'],true),
            'Both adapters use the selected personal key without charging the system allowance');
    }

    $settings['ai_active_provider']='anthropic';
    $requests=[];
    $shared=ai_generate_chat_response($query,[],[],$user,'main_ai',['surface'=>'cloud_mission']);
    check(!empty($shared['ok'])&&$shared['model']===$customModel&&$preflightCalls===$previousPreflights
        &&in_array('Authorization: Bearer fixture-custom-personal',$requests[0]['headers'],true),
        'Private shared inference outside Conversation uses the account personal default without system preflight');
    fixture_funding();
    $requests=[];
    $shared=ai_generate_chat_response($query,[],[],$user,'main_ai',['surface'=>'cloud_mission']);
    check(!empty($shared['ok'])&&$shared['provider']==='anthropic'&&$preflightCalls===$previousPreflights+1
        &&in_array('x-api-key: fixture-routed-claude',$requests[0]['headers'],true),
        'Private shared inference with account VP3 funding retains subscription quota preflight');
    $previousPreflights=$preflightCalls;
    $settings['ai_active_provider']='local';

    vp3_ai_service_save_route_v1($pdo,'conversation',$customRoute,$fallback);
    $providerStatuses=['openai'=>401];
    foreach([$typed,$voice] as $respond){
        $expire();
        fixture_funding('own_key','openai');
        $requests=[];
        $onProviderRequest=static function():void {
            fixture_funding();
            $GLOBALS['onProviderRequest']=null;
        };
        check(empty($respond()['ok'])&&count($requests)===1&&$preflightCalls===$previousPreflights,
            'Changing account funding during a request blocks further provider attempts');
    }
    $expire();
    $providerStatuses=[];
    fixture_funding('own_key','openai');
    $pdo->exec("DELETE FROM user_llm_credentials WHERE user_id=7 AND provider='openai'");
    $requests=[];
    $textResponse=$typed();$voiceResponse=$voice();
    check(!empty($textResponse['ok'])&&!empty($voiceResponse['ok'])&&count($requests)===2
        &&array_column(array_column($requests,'payload'),'model')===['claude-haiku-4-5','claude-haiku-4-5']
        &&in_array('x-api-key: fixture-claude-personal',$requests[0]['headers'],true)
        &&in_array('x-api-key: fixture-claude-personal',$requests[1]['headers'],true)
        &&$preflightCalls===$previousPreflights,
        'A missing primary personal key uses the configured fallback with the same account funding');
    $pdo->exec('DELETE FROM user_llm_credentials WHERE user_id=7');
    $requests=[];
    check(($typed()['failure_code']??'')==='personal_route_unavailable'
        &&($voice()['failure_code']??'')==='personal_route_unavailable'&&$requests===[],
        'No available personal keys means no provider dispatch even when site keys exist');
    $cloud=vp3_agent_runtime_cloud_state_v420($user,$pdo,$context);
    check(!$cloud['ready']&&$cloud['reason']==='cloud_service_route_unavailable',
        'Configured Cloud readiness remains blocked when only site keys are available to a personal-funded account');
    vp3_ai_service_save_route_v1($pdo,'conversation',null,null);
    check(empty($typed()['ok'])&&empty($voice()['ok'])&&$requests===[],'Legacy personal default without a key fails closed');

    fixture_key('openai',$customModel,'fixture-before-rotation');
    $providerStatuses=['openai'=>429];
    $onProviderRequest=static function()use($customModel):void{
        fixture_key('openai',$customModel,'fixture-after-rotation');
        $GLOBALS['onProviderRequest']=null;
    };
    check(($typed()['failure_code']??'')==='personal_route_unavailable'&&count($requests)===1,
        'Legacy Conversation rechecks the selected key before a retry');
    $providerStatuses=[];

    $requests=[];
    $personal=['provider'=>'openai','model'=>'gpt-5.4-mini'];
    $initiative=static fn()=>ai_v100_with_service_context(['service'=>'initiative','background'=>true,'run_id'=>31,'agent_id'=>11,'conversation_id'=>18],
        static fn()=>ai_generate_chat_response($query,[],[],$user,'main_ai'));
    fixture_key('openai','gpt-5.4-mini','fixture-legacy-initiative');
    check(!empty($initiative()['ok'])&&count($requests)===1&&in_array('Authorization: Bearer fixture-legacy-initiative',$requests[0]['headers'],true),
        'Unconfigured Initiative retains legacy personal routing after service metering is enabled');
    $requests=[];
    vp3_ai_service_save_route_v1($pdo,'initiative',$personal,null);
    fixture_key('openai',$customModel,'fixture-initiative-personal');
    $initiativeResult=$initiative();
    check(!empty($initiativeResult['ok'])&&$initiativeResult['compute_source']==='user_provider'&&count($requests)===1
        &&in_array('Authorization: Bearer fixture-initiative-personal',$requests[0]['headers'],true)
        &&$requests[0]['payload']['model']==='gpt-5.4-mini',
        'Configured background Initiative uses the account funding choice and configured model');
    $row=$pdo->query('SELECT service_key,credential_source,is_background,run_id FROM ai_execution_ledger ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
    check($row===['service_key'=>'initiative','credential_source'=>'own_key','is_background'=>1,'run_id'=>31],'Initiative metering carries the worker run and background identity');
    $pdo->exec('DELETE FROM user_llm_credentials WHERE user_id=7');
    $requests=[];
    check(($initiative()['failure_code']??'')==='personal_route_unavailable'&&$requests===[],
        'A missing personal key stops background Initiative without charging the site');
    fixture_funding();
    check(!empty($initiative()['ok'])&&count($requests)===1
        &&in_array('Authorization: Bearer fixture-routed-openai',$requests[0]['headers'],true),
        'Changing the account to VP3 funding gives Initiative the configured site provider');

    vp3_ai_service_save_route_v1($pdo,'conversation',$fallback,null);
    $balanceText='Your credit balance is too low to access the Anthropic API.';
    $balanceError=['type'=>'error','error'=>['type'=>'invalid_request_error',
        'message'=>$balanceText.' Please go to Plans & Billing to upgrade or purchase credits.'],'request_id'=>'PRIVATE_PROVIDER_REQUEST'];
    $providerStatuses=['anthropic'=>400];$errorEnvelope=$balanceError;$creditObservations=[];
    foreach([$typed,$voice] as $respond){
        $expire();
        $result=$respond();
        $row=$pdo->query('SELECT service_status,cost_rate_source FROM ai_execution_ledger ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        check(($result['failure_code']??null)==='anthropic_credit_balance_low'&&($result['status']??null)===400
            &&empty($result['quota_exhausted'])&&!str_contains(json_encode($result,JSON_THROW_ON_ERROR),'PRIVATE_PROVIDER_REQUEST')
            &&$row===['service_status'=>'rejected','cost_rate_source'=>'provider_rejected'],
            'The exact Anthropic rejection is classified after settling the request without charge or exposing the raw response');
        check(str_contains(chat_local_answer('Hello',[],$result),'site administrator'),'System-funded Chat routes billing to its administrator');
    }
    check(count($creditObservations)===2&&array_slice($creditObservations[0],0,4)===[7,'system',hash('sha256','fixture-routed-claude'),true]
        &&array_slice($creditObservations[1],0,4)===array_slice($creditObservations[0],0,4)
        &&$creditObservations[0][4]>0&&$creditObservations[1][4]>=$creditObservations[0][4],
        'Text and streaming observe the exact system key with the physical request sequence');
    $expire();
    $errorEnvelope['error']['message']='The workspace spending limit was reached. '.$balanceText;
    check(($typed()['failure_code']??null)!=='anthropic_credit_balance_low'&&($voice()['failure_code']??null)!=='anthropic_credit_balance_low'
        &&count($creditObservations)===2,'Generic spend-limit errors or embedded matching text never trigger a balance notice');
    $errorEnvelope=$balanceError;$providerStatuses['anthropic']=402;
    check(($typed()['failure_code']??null)!=='anthropic_credit_balance_low'&&($voice()['failure_code']??null)!=='anthropic_credit_balance_low'
        &&count($creditObservations)===2,'Generic payment errors do not assert an exhausted Anthropic credit balance');
    $providerStatuses=['anthropic'=>400];
    fixture_funding('own_key','anthropic');
    fixture_key('anthropic','claude-haiku-4-5','fixture-current-claude-personal');
    $result=$typed();
    check(str_contains(chat_local_answer('Hello',[],$result),'your API key')&&str_contains(chat_local_answer('Hello',[],$result),'Anthropic Console')
        &&array_slice(end($creditObservations),0,4)===[7,'own_key',hash('sha256','fixture-current-claude-personal'),true],
        'An exhausted personal key identifies the owner’s Anthropic billing without mixing it with system tokens');
    $expire();
    $participantScope=['participant_id'=>2];
    $seen=count($creditObservations);$result=$voice();
    check(count($creditObservations)===$seen&&!str_contains(chat_local_answer('Hello',[],$result),'Anthropic Console'),
        'Participant sessions cannot enqueue or receive private billing details');
    $participantScope=null;
    $providerStatuses=[];
    check(!empty($voice()['ok'])&&array_slice(end($creditObservations),0,4)===[7,'own_key',hash('sha256','fixture-current-claude-personal'),false],
        'A successful dispatch can clear only the same current Anthropic credential’s balance notice');
    fixture_funding();
    vp3_ai_service_save_route_v1($pdo,'conversation',$fallback,$primary);
    $providerStatuses=['anthropic'=>400];
    $before=count($requests);$result=$typed();
    check(!empty($result['ok'])&&$result['provider']==='openai'&&count($requests)===$before+2
        &&array_slice(end($creditObservations),0,4)===[7,'system',hash('sha256','fixture-routed-claude'),true],
        'A confirmed no-charge Anthropic rejection records its own balance while preserving configured provider fallback');
    $providerStatuses=[];$errorEnvelope=null;

    $expire();
    $signedIn=false;
    $providerStatuses=['anthropic'=>400];$errorEnvelope=$balanceError;
    vp3_ai_service_save_route_v1($pdo,'initiative',$fallback,null);
    $seen=count($creditObservations);$result=$initiative();
    check(($result['failure_code']??null)==='anthropic_credit_balance_low'&&count($creditObservations)===$seen+1
        &&array_slice(end($creditObservations),0,4)===[7,'system',hash('sha256','fixture-routed-claude'),true],
        'The bound background Initiative worker can record the confirmed Anthropic credit rejection while the owner is away');
    vp3_ai_service_save_route_v1($pdo,'conversation',$fallback,null);
    $expire();
    $seen=count($creditObservations);
    check(($typed()['failure_code']??null)==='anthropic_credit_balance_low'&&count($creditObservations)===$seen,
        'An inference callback without the owner session cannot publish a private Chat notice');
    $signedIn=true;$providerStatuses=[];$errorEnvelope=null;

    $pdo->exec('CREATE TABLE agent_workflow_runs(id INTEGER PRIMARY KEY)');
    vp3_coding_canvas_response_schema_v1($pdo);
    $buildModel=['provider'=>'openai','model'=>$customModel];
    $nextModel=['provider'=>'anthropic','model'=>'claude-haiku-5-5'];
    foreach([$buildModel,$nextModel] as $model){
        vp3_ai_service_save_model_v1($pdo,$model['provider'],$model['model'],'Fixture coding model',VP3_AI_CODING_SERVICES_V1);
    }
    foreach(VP3_AI_CODING_SERVICES_V1 as $service)vp3_ai_service_save_route_v1($pdo,$service,$nextModel,null);
    vp3_coding_canvas_model_save_v1($pdo,$user,$buildModel);
    $buildPin=vp3_coding_canvas_model_resolve_v1($pdo,$user);
    $source=['html'=>'<button id="increase">Count</button><output id="total">0</output>',
        'css'=>'button { color: navy; }','js'=>"CanvasUI.on('#increase', 'click', () => CanvasUI.text('#total', '1')); "];
    $canvas=['title'=>'  Click counter  ']+$source;
    $codingReply=static function(string $provider)use($canvas):array{
        $content=json_encode($canvas,JSON_THROW_ON_ERROR);
        $usage=['input_tokens'=>210,'output_tokens'=>75];
        return $provider==='openai'
            ?['output'=>[['content'=>[['type'=>'output_text','text'=>$content]]]],'usage'=>$usage,'status'=>'completed','id'=>'openai-canvas-1']
            :['content'=>[['type'=>'text','text'=>"```json\n".$content."\n```"]],'usage'=>$usage,'stop_reason'=>'end_turn','id'=>'anthropic-canvas-1'];
    };
    $requests=[];$packageDebits=[];$previousPreflights=$preflightCalls;
    $attribution=['agent_id'=>11,'conversation_id'=>18];
    $build=vp3_coding_canvas_generate_v1($pdo,$user,$buildPin,'1201','build','Build a counter.',null,null,$attribution);
    check($build['title']==='Click counter'&&$build['artifact']===$source&&$build['usage']['total_tokens']===285
        &&count($requests)===1&&$requests[0]['payload']['model']===$customModel&&!$requests[0]['payload']['store']
        &&in_array('Authorization: Bearer fixture-routed-openai',$requests[0]['headers'],true)
        &&$preflightCalls===$previousPreflights+1&&count($packageDebits)===1&&$packageDebits[0][2]==='code_build',
        'Canvas build dispatches the selected model, validates its source, and settles one package debit');
    check(str_contains($requests[0]['payload']['instructions'],'isolated worker')
        &&str_contains($requests[0]['payload']['instructions'],'CanvasData.save')
        &&!array_key_exists('tools',$requests[0]['payload'])&&count($requests[0]['payload']['input'])===1,
        'Canvas build receives only its request and the private preview contract');

    vp3_coding_canvas_model_save_v1($pdo,$user,$nextModel);
    $repair=vp3_coding_canvas_generate_v1($pdo,$user,$buildPin,'1201','repair','Repair the counter.',$source,'Click did not update the total.',$attribution);
    $repairInput=json_decode($requests[1]['payload']['input'][0]['content'],true,8,JSON_THROW_ON_ERROR);
    $rows=$pdo->query('SELECT id,agent_id,conversation_id,run_id,service_key,service_job_key FROM ai_execution_ledger ORDER BY id DESC LIMIT 2')->fetchAll(\PDO::FETCH_ASSOC);
    check(count($requests)===2&&$requests[1]['payload']['model']===$customModel&&$packageDebits[1][2]==='code_repair'
        &&$repairInput===['request'=>'Repair the counter.','previous_source'=>$source,'diagnostic'=>'Click did not update the total.']
        &&$rows[0]['service_job_key']===$rows[1]['service_job_key']&&array_column($rows,'service_key')===['code_repair','code_build']
        &&array_column($rows,'run_id')===[1201,1201]&&array_column($rows,'agent_id')===[11,11]&&array_column($rows,'conversation_id')===[18,18]
        &&[$repair['service_attempt_ids'][0],$build['service_attempt_ids'][0]]===array_column($rows,'id'),
        'Repair keeps the saved pin after the user selects another model and shares the build job identifier');

    $newPin=vp3_coding_canvas_model_resolve_v1($pdo,$user);
    $claude=vp3_coding_canvas_generate_v1($pdo,$user,$newPin,'fixture-canvas-2','build','Build another counter.');
    check($claude['artifact']===$source&&$requests[2]['payload']['model']===$nextModel['model']
        &&$requests[2]['payload']['thinking']['type']==='disabled'&&in_array('x-api-key: fixture-routed-claude',$requests[2]['headers'],true),
        'The next Canvas run uses the newly selected Anthropic model through the same provider adapter');

    $providerStatuses=['anthropic'=>429];$requests=[];$debits=count($packageDebits);
    try{
        vp3_coding_canvas_generate_v1($pdo,$user,$newPin,'fixture-canvas-3','build','Build a rate-limited Canvas.');
        throw new \LogicException('Accepted a rejected provider response.');
    }catch(\RuntimeException $error){
        check($error->getCode()===502&&str_contains($error->getMessage(),'rate-limited')&&count($requests)===1&&count($packageDebits)===$debits,
            'A Canvas provider rejection does not retry or debit the account');
    }
    $providerStatuses=[];
    $codingReply=static fn():array=>['content'=>[['type'=>'text','text'=>json_encode(array_replace($canvas,['html'=>'<iframe src="https://example.com"></iframe>']))]],
        'usage'=>['input_tokens'=>210,'output_tokens'=>75],'stop_reason'=>'end_turn'];
    try{
        vp3_coding_canvas_generate_v1($pdo,$user,$newPin,'fixture-canvas-4','build','Build a Canvas with invalid output.');
        throw new \LogicException('Accepted invalid Canvas markup.');
    }catch(\RuntimeException $error){
        check($error->getCode()===502&&str_contains($error->getMessage(),'invalid Canvas')&&count($packageDebits)===$debits+1,
            'A billed provider response with unsafe markup is rejected before a Canvas can be saved');
    }
    $codingReply=static fn():array=>['content'=>[['type'=>'text','text'=>json_encode($canvas)]]];
    try{
        vp3_coding_canvas_generate_v1($pdo,$user,$newPin,'fixture-canvas-5','build','Build without reporting usage.');
        throw new \LogicException('Accepted a Canvas with unknown usage.');
    }catch(\RuntimeException $error){
        check($error->getCode()===502&&str_contains($error->getMessage(),'confirm usage')
            &&$pdo->query('SELECT service_status FROM ai_execution_ledger ORDER BY id DESC LIMIT 1')->fetchColumn()==='unknown'
            &&count($packageDebits)===$debits+1,'Unknown provider usage remains in the ledger without a fabricated debit or successful Canvas');
    }
    fixture_funding('own_key','anthropic');
    fixture_key('anthropic','claude-haiku-4-5','fixture-personal-coding');
    $requests=[];
    try{
        vp3_coding_canvas_generate_v1($pdo,$user,$newPin,'fixture-canvas-6','build','Build after changing funding.');
        throw new \LogicException('Accepted an obsolete Canvas funding pin.');
    }catch(\RuntimeException $error){
        check($error->getCode()===409&&$requests===[],'Changing account funding invalidates a saved run before provider dispatch');
    }
    $personalPin=vp3_coding_canvas_model_resolve_v1($pdo,$user);
    $codingReply=static fn():array=>['content'=>[['type'=>'text','text'=>json_encode($canvas)]],'usage'=>['input_tokens'=>210,'output_tokens'=>75]];
    $previousPreflights=$preflightCalls;
    $personalCanvas=vp3_coding_canvas_generate_v1($pdo,$user,$personalPin,'fixture-canvas-7','build','Build with my account provider.');
    check($personalCanvas['artifact']===$source&&count($requests)===1&&$requests[0]['payload']['model']===$nextModel['model']
        &&in_array('x-api-key: fixture-personal-coding',$requests[0]['headers'],true)
        &&$preflightCalls===$previousPreflights&&count($packageDebits)===$debits+1,
        'A personal-funded Canvas uses the account provider credential with the selected model and skips package preflight and debit');
    echo 'CLOUD_PROVIDER_PRESERVATION=PASS ('.$checks." assertions; HTTP mocked)\n";
} finally {
    $paths=is_dir($root)?new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST):[];
    foreach($paths as $path){if($path->isDir())rmdir($path->getPathname());else unlink($path->getPathname());}
    if(is_dir($root))rmdir($root);
}
