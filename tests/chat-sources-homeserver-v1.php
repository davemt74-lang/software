<?php
declare(strict_types=1);
// Production source route/generator and the real HTTPS/relay adapter; only the
// runtime-plan inputs and final HomeServer operations are deterministic doubles.
const VP3_CHAT_SOURCES_PROTOCOL_V1='vp3.chat-sources.v1';
$source=file_get_contents(dirname(__DIR__).'/includes/chat-sources-chat-v1.php');
$start=strpos($source,'function vp3_chat_sources_instructions_v1(');$end=strpos($source,'/** One reviewed instruction',$start);
eval(substr($source,$start,$end-$start));
$adapter=file_get_contents(dirname(__DIR__).'/includes/homeserver-agent-v018.php');
$start=strpos($adapter,'function homeserver_agent_v018_execute(');$end=strpos($adapter,'/**',$start);
eval(substr($adapter,$start,$end-$start));
$pdo=new PDO('sqlite::memory:');$checks=0;$homeCalls=0;$cloudCalls=0;$guards=0;$credentials=true;
$transport='vp3_https';$scenario='ready';$wire=[];
$scope=['user'=>['id'=>1],'agent_id'=>7,'conversation_id'=>11];
$service=['service'=>'conversation','stage'=>VP3_CHAT_SOURCES_PROTOCOL_V1,'agent_id'=>7,'conversation_id'=>11,'background'=>false];
$home=['blocked'=>false,'route'=>'homeserver','requested_preference'=>'homeserver_only','effective_preference'=>'homeserver_only',
    'policy_source'=>'agent','compute_policy'=>['agent_override'=>'homeserver_only'],'try_homeserver'=>true,'homeserver_cloud_allowed'=>false,
    'home'=>['supported'=>true,'cloud_allowed'=>false,'scope_checked'=>true],'cloud'=>['ready'=>true,'entitled'=>true,'reason'=>'cloud_ready']];
$plan=$home;
function csh_check(bool $ok,string $label):void
{if(!$ok)throw new RuntimeException($label);++$GLOBALS['checks'];echo 'PASS '.$label.PHP_EOL;}
function csh_reject(callable $work,string $label,int $status):void
{try{$work();}catch(DomainException $error){if($error->getCode()!==$status)throw $error;csh_check(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);}
function vp3_agent_runtime_plan_v420(PDO $pdo,array $user,int $agent,string $surface,array $service):array
{if($user['id']!==1||$agent!==7||$surface!=='chat'||$service['background']!==false)throw new LogicException('Wrong native route scope');return $GLOBALS['plan'];}
function vp3_agent_runtime_block_message_v420(array $plan):string{return 'The selected compute route is unavailable.';}
function homeserver_agent_v018_credentials(int $owner,bool $readOnly=false,?PDO $pdo=null):?array
{if($owner!==1||!$readOnly||!$pdo instanceof PDO)throw new LogicException('Use current read-only credentials.');return $GLOBALS['credentials']?['transport'=>$GLOBALS['transport'],'home'=>'private-home-token','relay'=>'private-relay-token','user_id'=>1]:null;}
function csh_remote(string $operation,array $payload):array
{
    if($operation!=='agent.chat')throw new LogicException('Wrong HomeServer operation.');
    ++$GLOBALS['homeCalls'];$GLOBALS['wire']=$payload;
    if($GLOBALS['scenario']==='unknown')throw new DomainException('HomeServer response was lost.',503);
    $result=['read_only'=>true,'reply'=>'The first quote includes a warranty. [S1]','compute_source'=>'homeserver_local',
        'tools'=>['call_count'=>0,'run_ids'=>[],'action_request_ids'=>[]]];
    switch($GLOBALS['scenario']){
        case 'no_ack':unset($result['read_only']);break;
        case 'tool':$result['tools']['call_count']=1;break;
        case 'action':$result['tools']['action_request_ids']=['unapproved'];break;
        case 'run':$result['tools']['run_ids']=['unapproved'];break;
        case 'cloud':$result['compute_source']='vp3_cloud';break;
    }
    return $result;
}
function homeserver_execution_v230_execute(int $owner,string $operation,array $payload):array
{if($owner!==1)throw new LogicException('Wrong owner');return ['result'=>csh_remote($operation,$payload),'execution'=>['id'=>'fixture']];}
function homeserver_vp3_remote_operation_for_user(int $owner,string $operation,array $payload,string $home):array
{if($owner!==1||$home!=='private-home-token')throw new LogicException('Wrong owner/paired target');return csh_remote($operation,$payload);}
function ai_v100_with_service_context(array $service,callable $work):array{return $work();}
function ai_generate_chat_response(...$arguments):array{++$GLOBALS['cloudCalls'];throw new LogicException('No Cloud fallback is permitted.');}
$prompt=json_encode(['owner_request'=>'Compare these quotes','sources'=>[['label'=>'S1','text'=>'Warranty is twelve months.'],['label'=>'S2','text'=>'Warranty is not specified.']]],JSON_THROW_ON_ERROR);
$selected=vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt);
$guard=static function()use($pdo,$scope,$service,$prompt,$selected):bool{++$GLOBALS['guards'];vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt,$selected);return true;};
$answer=vp3_chat_sources_generate_v1($pdo,$scope,$prompt,$service,$selected,$guard);
csh_check($answer['ok']&&$homeCalls===1&&$cloudCalls===0&&$guards===1&&$wire['message']===vp3_chat_sources_instructions_v1()."\n\n".$prompt,
    'a bounded HomeServer source request uses the real HTTPS adapter with the exact complete reviewed packet');
csh_check($wire['read_only']===true&&$wire['cloud_allowed']===false&&$wire['include_memory']===false&&$wire['include_knowledge']===false
    &&$wire['include_contacts']===false&&$wire['max_context_chars']===6000&&!isset($wire['conversation_id']),
    'source analysis disables tools, ambient private context and legacy remote conversation reuse');
$transport='custom_websocket';vp3_chat_sources_generate_v1($pdo,$scope,$prompt,$service,$selected,$guard);
csh_check($homeCalls===2&&$cloudCalls===0,'the existing owner-aware relay adapter supports the same bounded read-only request');
$before=$homeCalls;csh_reject(static fn()=>vp3_chat_sources_route_v1($pdo,$scope,$service,str_repeat('x',6000)),
    'oversize source packets are rejected before HomeServer dispatch instead of silently truncating',422);
csh_check($homeCalls===$before&&$cloudCalls===0,'oversize rejection does not change compute preference or dispatch to Cloud');
foreach(['no_ack','tool','action','run','cloud'] as $scenario){$before=$homeCalls;
    csh_reject(static fn()=>vp3_chat_sources_generate_v1($pdo,$scope,$prompt,$service,$selected,$guard),
        'HomeServer '.$scenario.' cannot be accepted as an authorized read-only analysis',409);
    csh_check($homeCalls===$before+1&&$cloudCalls===0,'HomeServer '.$scenario.' never triggers a retry or Cloud fallback');}
$scenario='unknown';$before=$homeCalls;csh_reject(static fn()=>vp3_chat_sources_generate_v1($pdo,$scope,$prompt,$service,$selected,$guard),
    'a lost HomeServer response remains unconfirmed',503);
csh_check($homeCalls===$before+1&&$cloudCalls===0,'unknown HomeServer results are not automatically repeated');
$scenario='ready';$credentials=false;$before=$homeCalls;csh_reject(static fn()=>vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt),
    'lost pairing blocks source routing without fallback',503);$credentials=true;
$plan['home']['cloud_allowed']=true;csh_reject(static fn()=>vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt,$selected),
    'a changed HomeServer privacy scope is rejected at the physical dispatch boundary',409);
$plan=$home;$plan['requested_preference']='vp3_cloud';csh_reject(static fn()=>vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt,$selected),
    'changed Agent compute preference cannot silently redirect a reviewed request',409);
$plan=$home;$plan['homeserver_cloud_allowed']=true;csh_reject(static fn()=>vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt,$selected),
    'changed HomeServer Cloud delegation permission requires a new review',409);
$plan=$home;$plan['blocked']=true;csh_reject(static fn()=>vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt,$selected),
    'an unavailable HomeServer cannot fall back after the source route was chosen',503);
csh_check($homeCalls===$before&&$cloudCalls===0,'all late route and privacy rejections occur before transport');
$plan=['blocked'=>false,'route'=>'vp3_cloud','requested_preference'=>'vp3_cloud','effective_preference'=>'vp3_cloud',
    'policy_source'=>'agent','compute_policy'=>['agent_override'=>'vp3_cloud'],'try_homeserver'=>false,'homeserver_cloud_allowed'=>false,
    'home'=>['supported'=>false,'cloud_allowed'=>true,'scope_checked'=>false],'cloud'=>['ready'=>true,'entitled'=>true,'reason'=>'cloud_ready']];
$cloud=vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt);$plan['blocked']=true;$plan['route']='none';$plan['cloud']['ready']=false;$plan['cloud']['reason']='cloud_balance_exhausted';
csh_check(vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt,$cloud)===$cloud,
    'Cloud keeps its own held token reservation only under unchanged approved compute authority');
$plan['home']['cloud_allowed']=false;csh_reject(static fn()=>vp3_chat_sources_route_v1($pdo,$scope,$service,$prompt,$cloud),
    'held Cloud credits cannot bypass a changed privacy scope',409);
echo 'CHAT_SOURCES_HOMESERVER_V1=PASS ('.$checks.' assertions; production route, generator and adapters)'.PHP_EOL;
