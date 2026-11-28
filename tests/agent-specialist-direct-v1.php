<?php
declare(strict_types=1);

namespace {
    require __DIR__.'/fixtures/specialist-runtime-v1.php';
    require_once dirname(__DIR__).'/includes/agent-specialist-native-v1.php';
    require_once dirname(__DIR__).'/includes/ai-runtime-v100.php';
    require_once dirname(__DIR__).'/includes/ai-usage-accounting-v032.php';

    // Funding choice is fixed; management, private Soul storage and the existing
    // canonical execution ledger are the real production implementations.
    function vp3_user_llm_v1_effective(PDO $pdo,array $user): array
    { return ['route'=>'own_key','provider'=>$GLOBALS['directProvider'],'model'=>'fixture','api_key'=>'fixture-only']; }
    function vp3_user_llm_v1_funding(PDO $pdo,array $user): string { return 'own_key'; }
}

namespace SpecialistDirectRegression {
    use PDO;
    use RuntimeException;
    use Throwable;
    use Vp3SpecialistRuntimeV1;
    use Vp3SpecialistUnavailableV1;

    function function_exists(string $name): bool
    { return \function_exists(__NAMESPACE__.'\\'.$name)||\function_exists($name); }
    function ai_active_provider(): string { return $GLOBALS['directProvider']; }
    function ai_provider_ready(string $provider): bool { return true; }
    function ai_provider_model(string $provider): string { return 'fixture'; }
    function ai_provider_api_key(string $provider): string { return 'fixture-public-only'; }
    function ai_haiku55_request(array $payload): array { return $payload; }
    function ai_v100_rate_limit(string $scope,array $user): void {}
    function ai_v100_telemetry(array $event): void {}
    function vp3_ai_budget_pause_v1(int $microseconds): bool { return true; }

    // Exercise the actual transport's retry loop, callbacks and observation.
    // Only the physical socket is replaced: no provider or credential is used.
    foreach(['CURLOPT_POST','CURLOPT_RETURNTRANSFER','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT',
        'CURLOPT_HTTPHEADER','CURLOPT_POSTFIELDS','CURLOPT_FOLLOWLOCATION','CURLOPT_SSL_VERIFYPEER',
        'CURLOPT_SSL_VERIFYHOST','CURLINFO_HTTP_CODE'] as $index=>$constant) {
        if(!\defined($constant))\define($constant,60000+$index);
    }
    function curl_init(string $endpoint): object { return (object)['endpoint'=>$endpoint,'options'=>[]]; }
    function curl_setopt_array(object $handle,array $options): bool { $handle->options=$options; return true; }
    function curl_setopt(object $handle,int $key,mixed $value): bool { $handle->options[$key]=$value; return true; }
    function curl_getinfo(object $handle,int $key): int { return $GLOBALS['directStatus']; }
    function curl_error(object $handle): string { return ''; }
    function curl_close(object $handle): void {}
    function curl_exec(object $handle): string
    {
        $GLOBALS['directRequests'][]=['endpoint'=>$handle->endpoint,
            'payload'=>json_decode($handle->options[CURLOPT_POSTFIELDS],true)];
        if(isset($GLOBALS['directTransportHook']))($GLOBALS['directTransportHook'])();
        if($GLOBALS['directStatus']!==200)return json_encode(['error'=>['message'=>'Fixture transient failure.']]);
        return json_encode(['id'=>'fixture-request-'.count($GLOBALS['directRequests']),
            'usage'=>['input_tokens'=>8,'output_tokens'=>2,'total_tokens'=>10],
            'output'=>[['content'=>[['type'=>'output_text','text'=>'Verified direct result.']]]],
            'content'=>[['type'=>'text','text'=>'Verified direct result.']]]);
    }

    // Evaluate unchanged production bodies in the socket-double namespace.
    // Global runtime objects remain sealed and cannot be replaced by arrays.
    foreach(['ai-direct-account-v1.php','artist-listening-transcript.php','agent-operator-live-assist-v1.php'] as $file) {
        $source=file_get_contents(dirname(__DIR__).'/includes/'.$file);
        $source=preg_replace('/^require_once __DIR__[^\n]*\n/m','',$source);
        $source=str_replace('__DIR__',var_export(dirname(__DIR__).'/includes',true),$source);
        eval('namespace '.__NAMESPACE__.'; use \\PDO; use \\PDOException; use \\Throwable; use \\RuntimeException;'
            .'use \\Vp3SpecialistRuntimeV1; use \\Vp3SpecialistUnavailableV1;'
            .substr($source,strpos($source,'declare(strict_types=1);')+strlen('declare(strict_types=1);')));
    }
    $source=file_get_contents(dirname(__DIR__).'/includes/ai-settings.php');
    $start=strpos($source,'function ai_curl_json(');$end=strpos($source,'function ai_openai_response(',$start);
    eval('namespace '.__NAMESPACE__.'; use \\Throwable; use \\Vp3SpecialistUnavailableV1; use \\AiV100ServiceMeter;'
        .substr($source,$start,$end-$start));

    $pdo=\db();
    $pdo->exec("CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,agent_id INTEGER,
        conversation_id INTEGER,cloud_ledger_id INTEGER UNIQUE,trace_id TEXT,source TEXT,provider TEXT,model TEXT,
        input_tokens INTEGER,output_tokens INTEGER,total_tokens INTEGER,cloud_tokens_charged INTEGER,estimated_cost_micros INTEGER,
        cost_currency TEXT,cost_rate_source TEXT,homeserver_state TEXT,fallback_used INTEGER,failure_class TEXT,
        latency_ms INTEGER,run_id INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    \vp3_ai_service_usage_ensure_schema_v1($pdo);
    \vp3_specialist_management_ensure_schema_v1($pdo);
    \vp3_specialist_management_migrate_existing_accounts_v1($pdo);
    $user=\sr_user();
    $GLOBALS['directRequests']=[];$GLOBALS['directStatus']=200;
    $last=static fn():array=>$pdo->query('SELECT * FROM ai_execution_ledger ORDER BY id DESC LIMIT 1')->fetch();
    $count=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM ai_execution_ledger')->fetchColumn();
    $matches=static fn(array $row,array $receipt):bool=>$row['specialist_key']===$receipt['specialist_key']
        &&$row['specialist_soul_revision']===$receipt['specialist_soul_revision']
        &&(int)$row['specialist_soul_version']===$receipt['specialist_soul_version'];

    foreach(['openai','anthropic'] as $provider) {
        $GLOBALS['directProvider']=$provider;
        \sr_edit('transcripts',['enabled'=>true]);
        $snapshot=Vp3SpecialistRuntimeV1::begin($pdo,$user,'transcripts');
        $route=vp3_ai_direct_account_route_v1($user);
        $payload=$provider==='openai'?['input'=>'Private request.'.$snapshot->instructions(),'max_output_tokens'=>100]
            :['messages'=>[['role'=>'user','content'=>'Private request.'.$snapshot->instructions()]],'max_tokens'=>100];
        $GLOBALS['directStatus']=503;
        $GLOBALS['directTransportHook']=static function():void {
            unset($GLOBALS['directTransportHook']);\sr_edit('transcripts',['enabled'=>false]);
        };
        $before=count($GLOBALS['directRequests']);$rows=$count();$nativeGuards=0;
        $result=vp3_ai_direct_authority_scope_v1(static function()use(&$nativeGuards):void{$nativeGuards++;},
            static fn()=>vp3_ai_direct_request_v1($user,$route,'transcription',$payload,5,$snapshot));
        \sr_check(count($GLOBALS['directRequests'])===$before+1,
            $provider.' direct retry stops before a second physical dispatch after specialist revocation');
        \sr_check(($result['failure_code']??'')==='specialist_unavailable'&&$nativeGuards>=3,
            $provider.' retry denial preserves specialist stop status and the original native authority guard');
        \sr_check($count()===$rows+1&&$matches($last(),$snapshot->receipt())&&(int)$last()['usage_known']===0,
            $provider.' dispatched failed attempt retains exact Soul attribution and honest unknown usage');

        \sr_edit('transcripts',['enabled'=>true]);$before=count($GLOBALS['directRequests']);$rows=$count();
        $GLOBALS['directTransportHook']=static function():void {
            unset($GLOBALS['directTransportHook']);\sr_edit('transcripts',['enabled'=>false]);
        };
        \sr_reject(static fn()=>artist_listening_v237_ai('A native transcription interrupted during its first attempt.',$user),
            $provider.' actual transcription adapter rejects its interrupted retry');
        \sr_check(count($GLOBALS['directRequests'])===$before+1&&$count()===$rows+1&&$last()['specialist_key']==='transcripts',
            $provider.' actual transcription retry sends and attributes exactly one physical attempt');

        $GLOBALS['directStatus']=200;\sr_edit('transcripts',['enabled'=>true]);
        $soul=\agent_brain_soul_profile_v1($user,'transcripts');
        \agent_brain_soul_update_v1($user,'transcripts',$soul['revision'],'save',"Private indigo transcript preferences.\n");
        $snapshot=Vp3SpecialistRuntimeV1::begin($pdo,$user,'transcripts');
        $GLOBALS['directTransportHook']=static function()use($user):void {
            unset($GLOBALS['directTransportHook']);$soul=\agent_brain_soul_profile_v1($user,'transcripts');
            \agent_brain_soul_update_v1($user,'transcripts',$soul['revision'],'save',"Private turquoise transcript preferences.\n");
        };
        $reply=artist_listening_v237_ai('Analyze my private transcript.',$user);
        $request=end($GLOBALS['directRequests']);$row=$last();
        \sr_check($reply['answer']==='Verified direct result.'&&str_contains(json_encode($request['payload']),'indigo')
            &&!str_contains(json_encode($request['payload']),'turquoise')&&$matches($row,$snapshot->receipt()),
            $provider.' native transcription records the same captured Soul that the actual request used');
        \sr_check((int)$row['user_id']===1&&$row['source']==='user_provider'&&$row['service_stage']==='transcription'
            &&(int)$row['total_tokens']===10&&(int)$row['cloud_tokens_charged']===0
            &&!str_contains(json_encode($row),'indigo'),
            $provider.' existing canonical accounting preserves owner, funding and usage without storing private Soul text');
        artist_listening_v237_ai('Analyze the next private transcript.',$user);
        \sr_check($last()['specialist_soul_revision']!==$snapshot->receipt()['specialist_soul_revision']
            &&str_contains(json_encode(end($GLOBALS['directRequests'])['payload']),'turquoise'),
            $provider.' next transcription independently records the newly selected Soul version');
        $snapshot=Vp3SpecialistRuntimeV1::begin($pdo,$user,'transcripts');
        $research=artist_listening_v237_research(['Verify a private transcript topic.'],$user);
        \sr_check($research['text']==='Verified direct result.'&&$matches($last(),$snapshot->receipt()),
            $provider.' native private transcript research records its selected specialist Soul');

        \sr_edit('operator',['enabled'=>true]);
        $soul=\agent_brain_soul_profile_v1($user,'operator');
        \agent_brain_soul_update_v1($user,'operator',$soul['revision'],'save',"Private silver coaching preferences.\n");
        $snapshot=Vp3SpecialistRuntimeV1::begin($pdo,$user,'operator');$nativeGuards=0;
        $guard=static function()use(&$nativeGuards):void{$nativeGuards++;};
        $reply=vp3_operator_live_suggestion_model_v1($user,[],$guard);
        \sr_check($reply==='Verified direct result.'&&$matches($last(),$snapshot->receipt())&&$nativeGuards>=4
            &&str_contains(json_encode(end($GLOBALS['directRequests'])['payload']),'silver'),
            $provider.' actual private Operator model call persists its exact Soul and composes native consent');
        vp3_operator_live_suggestion_model_v1($user,[],$guard,'Use only this approved recipient-facing instruction.');
        \sr_check($last()['specialist_key']===''&&$last()['specialist_soul_revision']===''
            &&$last()['specialist_soul_version']===null&&!str_contains(json_encode(end($GLOBALS['directRequests'])['payload']),'silver'),
            $provider.' recipient-facing Operator receives neither private Soul text nor private Soul attribution');

        // Native call consent remains independent of specialist enablement.
        // Both owner coaching and approved recipient participation recheck it
        // on physical retries, without adding a private Soul to participation.
        foreach([null,'Use only this approved recipient-facing instruction.'] as $instruction) {
            $consent=true;$GLOBALS['directStatus']=503;$before=count($GLOBALS['directRequests']);$rows=$count();
            $GLOBALS['directTransportHook']=static function()use(&$consent):void {
                unset($GLOBALS['directTransportHook']);$consent=false;
            };
            $consentGuard=static function()use(&$consent):void {
                if(!$consent)throw new RuntimeException('Native call consent changed.',403);
            };
            \sr_reject(static fn()=>vp3_operator_live_suggestion_model_v1($user,[],$consentGuard,$instruction),
                $provider.' actual Operator '.($instruction===null?'coaching':'participation').' stops on native consent revocation');
            \sr_check(count($GLOBALS['directRequests'])===$before+1&&$count()===$rows+1
                &&$last()['specialist_key']===($instruction===null?'operator':''),
                $provider.' Operator retry preserves exactly one real attempt with appropriate private attribution');
        }
        $GLOBALS['directStatus']=200;

        $research=artist_listening_v237_research(['Public Profile topic.'],$user,true);
        \sr_check($research['text']==='Verified direct result.'&&$last()['service_stage']==='profile_call_public'
            &&$last()['specialist_key']===''&&!str_contains(json_encode(end($GLOBALS['directRequests'])['payload']),'turquoise'),
            $provider.' public Profile research retains its independent route without private specialist metadata');
    }

    // Revocation by an existing source callback happens immediately before the
    // socket opens. It must not create a fictitious provider-attempt receipt.
    \sr_edit('transcripts',['enabled'=>true]);$snapshot=Vp3SpecialistRuntimeV1::begin($pdo,$user,'transcripts');
    $route=vp3_ai_direct_account_route_v1($user);$before=count($GLOBALS['directRequests']);$rows=$count();$guardCalls=0;
    $result=vp3_ai_direct_authority_scope_v1(static function()use(&$guardCalls):void {
        if(++$guardCalls===3)\sr_edit('transcripts',['enabled'=>false]);
    },static fn()=>vp3_ai_direct_request_v1($user,$route,'transcription',['max_tokens'=>100],5,$snapshot));
    \sr_check(($result['failure_code']??'')==='specialist_unavailable'&&count($GLOBALS['directRequests'])===$before&&$count()===$rows,
        'an immediate native callback revocation is rechecked before send and records no nonexistent provider attempt');

    \sr_edit('transcripts',['enabled'=>true]);$snapshot=Vp3SpecialistRuntimeV1::begin($pdo,$user,'transcripts');
    $before=count($GLOBALS['directRequests']);
    \sr_reject(static fn()=>vp3_ai_direct_request_v1(\sr_user(2),$route,'transcription',['max_tokens'=>100],5,$snapshot),
        'a direct request cannot attribute another owner’s sealed specialist');
    \sr_reject(static fn()=>vp3_ai_direct_request_v1($user,vp3_ai_direct_system_route_v1(),'profile_call_public',['max_tokens'=>100],5,$snapshot),
        'an explicit private specialist snapshot is rejected on a public Profile direct request');
    \sr_check(count($GLOBALS['directRequests'])===$before,'invalid owner and public snapshot bindings dispatch no provider requests');
    echo 'SPECIALIST_DIRECT_V1=PASS ('.$GLOBALS['runtimeChecks'].' checks)'.PHP_EOL;
}
