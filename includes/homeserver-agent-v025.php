<?php
declare(strict_types=1);

/**
 * VP3 v0.25 — stateless Agent Brain delegation to an explicitly capable
 * HomeServer while VP3 remains the canonical conversation/history owner.
 */
function homeserver_agent_v025_supported(int $userId): bool
{
    if($userId<1||!function_exists('homeserver_capability_v024_raw'))return false;
    $raw=homeserver_capability_v024_raw($userId);
    $features=homeserver_capability_v024_string_list($raw['features']??[]);
    return in_array('agent.delegation.v1',$features,true);
}

function homeserver_agent_v025_history(array $history): array
{
    $selected=[];$remaining=24000;
    foreach(array_reverse(array_slice($history,-12)) as $row){
        if(!is_array($row)||$remaining<1)continue;
        $role=strtolower(trim((string)($row['role']??'')));
        if(!in_array($role,['user','assistant'],true))continue;
        $content=trim((string)($row['message']??$row['content']??''));
        if($content==='')continue;
        $limit=min(6000,$remaining);
        if(mb_strlen($content)>$limit)$content=mb_substr($content,-$limit);
        $remaining-=mb_strlen($content);
        $selected[]=['role'=>$role,'content'=>$content];
    }
    return array_reverse($selected);
}

function homeserver_agent_v025_persona(array $principal,?array $activeAgent): array
{
    $name=mb_strimwidth(trim((string)($principal['display_name']??'Agent')),0,190,'');
    if($name==='')$name='Agent';
    $role=$activeAgent?trim((string)($activeAgent['agent_role']??'personal')):(string)($principal['kind']??'system');
    $role=preg_replace('/[^a-z0-9_-]/','',strtolower($role))?:'system';
    $instructions=$activeAgent?mb_strimwidth(trim((string)($activeAgent['instructions']??'')),0,4000,''):'';
    return ['name'=>$name,'role'=>mb_strimwidth($role,0,80,''),'instructions'=>$instructions];
}

function homeserver_agent_v025_surface(array $agentContext): array
{
    if(function_exists('agent_surface_v131_sanitize')){
        try{return agent_surface_v131_sanitize($agentContext);}catch(Throwable $e){}
    }
    return [
        'surface'=>'chat',
        'conversation_id'=>max(0,(int)($agentContext['conversation_id']??0)),
        'path'=>mb_strimwidth(trim((string)($agentContext['path']??'')),0,500,''),
    ];
}

/** Add current, server-resolved Gmail work facts through the shipped event contract. */
function homeserver_agent_v025_gmail_surface(array $surface,array $user,array $principal,int $conversationId,
    bool $knowledgeAllowed,array $projectKnowledge=[]): array
{
    // A browser-supplied event cannot impersonate this server-owned summary.
    $events=array_values(array_filter(is_array($surface['events']??null)?$surface['events']:[],
        static fn($event): bool=>is_array($event)&&($event['source']??'')!=='gmail_workspace_context'
            &&($event['event_kind']??'')!=='gmail_workspace'
            &&!str_starts_with((string)($event['id']??''),'gmail-workspace-')));
    $surface['events']=$events;
    if(!$knowledgeAllowed||$projectKnowledge||($surface['surface']??'chat')!=='chat'
        ||$conversationId<1||(int)($surface['conversation_id']??0)!==$conversationId
        ||!empty($surface['participants']['count'])
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        ||!function_exists('db'))return $surface;
    $pdo=db();
    if(!$pdo instanceof PDO)return $surface;
    try{
        if(!function_exists('agent_gmail_workspace_context_v1'))require_once __DIR__.'/agent-gmail-workspace-context-v1.php';
        $workspace=agent_gmail_workspace_context_v1($pdo,$user,$principal,$conversationId);
        $gmailEvents=agent_gmail_workspace_events_v1($workspace);
        if($gmailEvents)$surface['events']=array_slice(array_merge($gmailEvents,$events),0,8);
    }catch(Throwable $error){
        // Unknown workspace state is never represented as an empty inbox or a
        // successful send. Existing Chat routing remains available without it.
        $surface['events']=array_slice(array_merge([['id'=>'gmail-workspace-unavailable','type'=>'event',
            'event_kind'=>'gmail_workspace','title'=>'Gmail work state unavailable',
            'summary'=>'The current Gmail workspace could not be verified. Open the Gmail specialist to refresh it; do not infer draft counts, sends, replies, or completion.',
            'source'=>'gmail_workspace_context']],$events),0,8);
    }
    return $surface;
}

function homeserver_agent_v025_public_state(array $result): array
{
    $delegation=is_array($result['delegation']??null)?$result['delegation']:[];
    $mode=(string)($delegation['mode']??'legacy_stateful');
    if(!in_array($mode,['stateless_vp3_canonical','legacy_stateful'],true))$mode='legacy_stateful';
    return [
        'version'=>$mode==='stateless_vp3_canonical'?'v0.25':'v0.18',
        'mode'=>$mode,
        'canonical_conversation_owner'=>$mode==='stateless_vp3_canonical'?'vp3':'homeserver_mirror',
        'history_messages'=>max(0,min(12,(int)($delegation['history_messages']??0))),
        'surface_context'=>!empty($delegation['surface_context']),
    ];
}

function homeserver_agent_v025_chat(
    array $user,
    string $query,
    int $conversationId,
    array $history,
    array $principal,
    ?array $activeAgent,
    array $agentContext,
    bool $cloudAllowed=true,
    bool $knowledgeAllowed=true,
    array $projectKnowledge=[],
    ?array $localChoice=null
): ?array {
    homeserver_agent_v018_set_last_attempt(['attempted'=>false,'success'=>false,'failure_class'=>'none']);
    $userId=(int)($user['id']??0);
    $scopedOff=!$knowledgeAllowed&&!$projectKnowledge;
    if($projectKnowledge||$scopedOff){
        $raw=function_exists('homeserver_capability_v024_raw')?homeserver_capability_v024_raw($userId):[];
        $features=function_exists('homeserver_capability_v024_string_list')?homeserver_capability_v024_string_list($raw['features']??[]):[];
        if(!in_array('knowledge.context.scoped.r6',$features,true))return null;
    }
    if(!homeserver_agent_v025_supported($userId)){
        if($localChoice!==null)return null;
        // Legacy delegation cannot enforce Cloud folder/Knowledge opt-out.
        if(!$knowledgeAllowed||$projectKnowledge)return null;
        $legacy=homeserver_agent_v018_chat($user,$query,$conversationId,$cloudAllowed);
        if($legacy)$legacy['delegation']=['mode'=>'legacy_stateful','history_messages'=>0,'surface_context'=>false];
        return $legacy;
    }

    homeserver_agent_v018_set_last_attempt(['attempted'=>false,'success'=>false,'failure_class'=>'none']);
    if($userId<1||$conversationId<1||trim($query)===''||!function_exists('homeserver_agent_v018_execute'))return null;
    $credentials=homeserver_agent_v018_credentials($userId);
    if(!$credentials){
        homeserver_agent_v018_set_last_attempt(['attempted'=>false,'success'=>false,'failure_class'=>'homeserver_not_paired']);
        return null;
    }

    $boundedHistory=homeserver_agent_v025_history($history);
    $surface=homeserver_agent_v025_surface($agentContext);
    $surface=homeserver_agent_v025_gmail_surface($surface,$user,$principal,$conversationId,$knowledgeAllowed,$projectKnowledge);
    $payload=[
        'message'=>$query,
        'external_conversation_id'=>'vp3:'.$conversationId,
        'delegation'=>homeserver_agent_v025_persona($principal,$activeAgent),
        'history'=>$boundedHistory,
        'surface_context'=>$surface,
        'include_memory'=>true,
        'include_knowledge'=>$knowledgeAllowed&&!$projectKnowledge,
        'knowledge_scope_off_r6'=>$scopedOff,
        'include_contacts'=>true,
        'cloud_allowed'=>$cloudAllowed,
        'max_context_chars'=>12000,
    ];

    if($projectKnowledge)$payload['project_knowledge_r6']=$projectKnowledge;
    if($localChoice!==null){
        if($cloudAllowed||($credentials['transport']??'')!=='vp3_https')return null;
        $payload['chat_model_v1']=$localChoice['model'];
        $payload['_inventory_proof']=$localChoice['proof'];
    }
    $started=microtime(true);
    homeserver_agent_v018_set_last_attempt(['attempted'=>true,'success'=>false,'failure_class'=>'none']);
    try{
        // Reuse the canonical v2.3 Agent-compute execution boundary.
        // This is HTTPS-aware and preserves custom-relay compatibility through
        // homeserver_agent_v018_execute().
        $wrapped=homeserver_agent_v018_execute($userId,$credentials,$payload);
        $result=is_array($wrapped['result']??null)?$wrapped['result']:[];
        $executionReceipt=is_array($wrapped['execution_receipt']??null)?$wrapped['execution_receipt']:[];
    }catch(Throwable $e){
        $latency=max(0,(int)round((microtime(true)-$started)*1000));
        homeserver_agent_v018_set_last_attempt([
            'attempted'=>true,'success'=>false,'latency_ms'=>$latency,
            'failure_class'=>homeserver_agent_v018_failure_class($e->getMessage()),
        ]);
        if(function_exists('ai_v100_telemetry'))ai_v100_telemetry(['scope'=>'chat','user_id'=>$userId,'provider'=>'homeserver','status'=>'failed','service'=>'homeserver-v0.25-delegation']);
        return null;
    }

    $latency=max(0,(int)round((microtime(true)-$started)*1000));
    $reply=trim((string)($result['reply']??''));
    if($reply===''){
        homeserver_agent_v018_set_last_attempt(['attempted'=>true,'success'=>false,'latency_ms'=>$latency,'failure_class'=>'empty_response']);
        return null;
    }

    if($localChoice!==null){
        vp3_chat_verify_local_v1($userId,homeserver_https_v1300_session($userId),$localChoice['model'],$localChoice['proof']);
        require_once __DIR__.'/homeserver-executor-r7.php';
        $verified=homeserver_executor_r7_receipt($result,['provider'=>'ollama','model'=>$localChoice['model']]);
        $result['usage']=$verified['usage'];
        if(($result['provider']??null)!=='ollama'||($result['model']??null)!==$localChoice['model']
            ||($result['chat_model_v1']??null)!==$localChoice['model']||($result['compute_source']??null)!=='homeserver_local'
            ||($result['cloud_tokens_debited']??null)!==0){
            throw new RuntimeException('HomeServer did not verify the selected model. No Cloud fallback was used.',409);
        }
    }
    if($projectKnowledge){
        $receipt=$result['project_knowledge_r6']??null;
        if(!is_array($receipt)||($receipt['contract']??'')!=='vp3.project-knowledge.r6'||!is_string($receipt['fingerprint']??null)||!hash_equals((string)$projectKnowledge['fingerprint'],$receipt['fingerprint'])){homeserver_agent_v018_set_last_attempt(['attempted'=>true,'success'=>false,'latency_ms'=>$latency,'failure_class'=>'project_knowledge_receipt_mismatch']);return null;}
    }
    if($scopedOff&&($result['knowledge_scope_off_r6']??false)!==true){homeserver_agent_v018_set_last_attempt(['attempted'=>true,'success'=>false,'latency_ms'=>$latency,'failure_class'=>'knowledge_optout_receipt_missing']);return null;}
    $attempt=[
        'attempted'=>true,'success'=>true,'latency_ms'=>$latency,'failure_class'=>'none',
        'provider'=>(string)($result['provider']??'homeserver'),
        'model'=>(string)($result['model']??''),
        'compute_source'=>(string)($result['compute_source']??'homeserver'),
    ];
    homeserver_agent_v018_set_last_attempt($attempt);
    if(function_exists('ai_v100_telemetry'))ai_v100_telemetry([
        'scope'=>'chat','user_id'=>$userId,'provider'=>'homeserver','model'=>(string)($result['model']??''),'status'=>'success','service'=>'homeserver-v0.25-delegation',
        'input_tokens'=>(int)($result['usage']['prompt_tokens']??0),'output_tokens'=>(int)($result['usage']['completion_tokens']??0),'total_tokens'=>(int)($result['usage']['total_tokens']??0),
    ]);

    $remoteDelegation=is_array($result['delegation']??null)?$result['delegation']:[];
    return [
        'answer'=>$reply,
        'provider'=>(string)($result['provider']??'homeserver'),
        'model'=>(string)($result['model']??''),
        'compute_source'=>(string)($result['compute_source']??'homeserver'),
        'usage'=>is_array($result['usage']??null)?$result['usage']:[],
        'run_id'=>(int)($result['run_id']??0),
        'conversation_id'=>'',
        'cloud_tokens_debited'=>max(0,(int)($result['cloud_tokens_debited']??0)),
        'latency_ms'=>$latency,
        'project_knowledge_r6'=>$result['project_knowledge_r6']??null,
        'knowledge_scope_off_r6'=>($result['knowledge_scope_off_r6']??false)===true,
        'annotation_citations'=>array_values(array_filter((array)($result['context']['sources']??[]),static fn($r)=>is_array($r)&&($r['kind']??'')==='browser_annotation')),
        'execution_receipt'=>$executionReceipt??[],
        'delegation'=>[
            'mode'=>'stateless_vp3_canonical',
            'history_messages'=>max(0,min(12,(int)($remoteDelegation['history_messages']??count($boundedHistory)))),
            'surface_context'=>!empty($remoteDelegation['surface_context'])||!empty($surface),
        ],
    ];
}
