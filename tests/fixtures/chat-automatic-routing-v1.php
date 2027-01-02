<?php
declare(strict_types=1);

// Launched by chat-automatic-routing-browser-v1.mjs only, with a disposable
// database, empty web root, and native network transports disabled.
$root=getenv('VP3_ROUTING_TEST_DIR');
if(!in_array(PHP_SAPI,['cli','cli-server'],true)||!$root||!is_dir($root)
    ||function_exists('curl_init')||function_exists('curl_exec')||ini_get('allow_url_fopen')){
    http_response_code(404);exit(1);
}
define('STONEFELLOW_ROOT',$root);
const VP3_HOMESERVER_HTTPS_ONLINE_SECONDS=30;
$modules=dirname(__DIR__,2).'/includes/';
foreach(['subscription-entitlements-v340','agent-brain-v82','ai-runtime-v100','ai-settings','ai-service-usage-v1','user-llm-v1','agent-compute-v020','agent-compute-v023',
    'agent-chat-model-v1','agent-runtime-routing-v420','homeserver-agent-v025','agent-initiative-model-v1'] as $module){
    require_once $modules.$module.'.php';
}

$pdo=new PDO('sqlite:'.$root.'/test.sqlite',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$user=['id'=>1,'is_active'=>1,'role'=>'admin'];
$calls=[];
function url(string $path):string{return $path;}
function db():PDO{return $GLOBALS['pdo'];}
function current_user():array{return $GLOBALS['user'];}
function setting(string $key,mixed $default=''):mixed{
    $q=db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $q->execute([$key]);$value=$q->fetchColumn();
    return $value===false?$default:$value;
}
function save_setting(string $key,string $value):void{
    db()->prepare('INSERT OR REPLACE INTO settings VALUES (?,?)')->execute([$key,$value]);
}
function permission_v105_has():bool{return false;}
function booking_agent_available():bool{return false;}
function has_permission():bool{return true;}
function subscription_schema_ready():bool{return true;}
function subscription_current_for_user_id():?array{return null;}
function subscription_current():?array{return null;}
function subscription_has_entitlement():bool{return true;}
function subscription_ai_balance():array{return ['remaining'=>1000000];}
function subscription_ai_preflight():array{return ['reservation_id'=>0];}
function subscription_ai_commit_usage():void{++$GLOBALS['debits'];}
$debits=0;

// Only replace HTTP and relay I/O. Use the actual request, parser, service
// policy and execution meter on each side of these boundaries.
foreach(['CURLOPT_POST','CURLOPT_RETURNTRANSFER','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_CONNECTTIMEOUT_MS',
    'CURLOPT_TIMEOUT_MS','CURLOPT_HTTPHEADER','CURLOPT_POSTFIELDS','CURLOPT_FOLLOWLOCATION','CURLOPT_SSL_VERIFYPEER',
    'CURLOPT_SSL_VERIFYHOST','CURLINFO_HTTP_CODE'] as $i=>$name)if(!defined($name))define($name,50000+$i);
if(!function_exists('curl_init')){
    function curl_init(string $url):object{return (object)['host'=>parse_url($url,PHP_URL_HOST),'status'=>200];}
    function curl_setopt_array(object $ch,array $options):bool{$ch->options=$options;return true;}
    function curl_setopt(object $ch,int $key,mixed $value):bool{$ch->options[$key]=$value;return true;}
    function curl_getinfo(object $ch,int $key):int{return $ch->status;}
    function curl_error(object $ch):string{return '';}
    function curl_close(object $ch):void{}
    function curl_exec(object $ch):string{
        $provider=match($ch->host){'api.openai.com'=>'openai','api.anthropic.com'=>'anthropic'};
        $headers=implode("\n",$ch->options[CURLOPT_HTTPHEADER]);
        $payload=json_decode($ch->options[CURLOPT_POSTFIELDS],true,64,JSON_THROW_ON_ERROR);
        $GLOBALS['calls'][]=[$provider,$payload['model']];
        if(str_contains($headers,'fixture-rejected')){
            $ch->status=401;
            return '{"error":{"type":"authentication_error","message":"Unauthorized"}}';
        }
        if(!str_contains($headers,'fixture-'.$provider))throw new LogicException('Unexpected fixture key');
        $answer='{"jobs":[]}';
        $response=$provider==='openai'?['output_text'=>$answer]:['content'=>[['type'=>'text','text'=>$answer]]];
        return json_encode($response+['usage'=>['input_tokens'=>12,'output_tokens'=>6,'total_tokens'=>18]]);
    }
}
function home_online():bool{return setting('fixture_home')==='online';}
function homeserver_agent_v018_credentials():?array{return home_online()?['transport'=>'vp3_https']:null;}
function homeserver_capability_v024_raw():array{return ['features'=>['agent.delegation.v1']];}
function homeserver_capability_v024_string_list(array $items):array{return $items;}
function homeserver_capability_v024_registry():array{return [];}
function homeserver_capability_v024_resolve():array{return ['supported'=>true,'ready'=>home_online()];}
function homeserver_agent_v018_set_last_attempt(array $event):void{}
function homeserver_https_v1300_session(int $owner):?array{
    return home_online()?['user_id'=>$owner,'device_id'=>'fixture','session_token_hash'=>'fixture-only',
        'status'=>'active','last_seen_at'=>gmdate('Y-m-d H:i:s')]:null;
}
function homeserver_execution_v220_registry():array{
    return ['available'=>home_online(),'capabilities'=>['unified_execution'=>[
        'profile_safe_local_inference'=>['operation'=>'agent.infer.local','stateless'=>true,'local_only'=>true,
            'caller_supplied_context_only'=>true,'tools_enabled'=>false]]]];
}
function fixture_local_reply(string $model):array{
    $GLOBALS['calls'][]=['homeserver',$model];
    return ['result'=>['reply'=>'{"jobs":[]}','provider'=>'ollama','model'=>$model,'requested_provider'=>'ollama',
        'requested_model'=>$model,'chat_model_v1'=>$model,'compute_source'=>'homeserver_local','fallback'=>false,
        'cloud_tokens_debited'=>0,'stateless'=>true,'tools_enabled'=>false,
        'usage'=>['prompt_tokens'=>1,'completion_tokens'=>2,'total_tokens'=>3]]];
}
function homeserver_agent_v018_execute(int $owner,array $credentials,array $payload):array{
    if($payload['cloud_allowed'])throw new LogicException('Unexpected Cloud delegation');
    return fixture_local_reply($payload['chat_model_v1']??'local:8b');
}
function homeserver_execution_v230_execute(int $owner,string $operation,array $payload):array{
    if($operation!=='agent.infer.local')throw new LogicException('Unsafe worker dispatch');
    return fixture_local_reply('local:8b');
}

function fixture_initialize(PDO $pdo):void{
    $pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER,role TEXT);
        INSERT INTO users VALUES(1,1,'admin');
        CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,status TEXT,is_enabled INTEGER,starts_at TEXT,ends_at TEXT);
        CREATE TABLE ai_usage_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,request_key TEXT,package_tokens_used INTEGER,credit_tokens_used INTEGER);
        CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT);
        CREATE TABLE user_llm_preferences(user_id INTEGER PRIMARY KEY,route TEXT,provider TEXT);
        CREATE TABLE user_llm_credentials(user_id INTEGER,provider TEXT,encrypted_key TEXT,model TEXT);
        CREATE TABLE agent_compute_preferences(user_id INTEGER PRIMARY KEY,preference TEXT);
        INSERT INTO agent_compute_preferences VALUES(1,'auto');
        CREATE TABLE agent_compute_overrides(user_id INTEGER,agent_id INTEGER,preference TEXT);
        INSERT INTO agent_compute_overrides VALUES(1,0,'auto');
        CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
            trace_id TEXT,source TEXT,provider TEXT,model TEXT,input_tokens INTEGER,output_tokens INTEGER,total_tokens INTEGER,
            cloud_tokens_charged INTEGER,estimated_cost_micros INTEGER,cost_rate_source TEXT,failure_class TEXT,
            latency_ms INTEGER,run_id INTEGER,cloud_ledger_id INTEGER,created_at TEXT);");
    vp3_ai_service_usage_ensure_schema_v1($pdo);
    vp3_specialist_management_ensure_schema_v1($pdo);
    $state=vp3_specialist_management_state_v1($pdo,current_user());
    foreach($state['specialists'] as $row){
        if(!$row['enabled']&&$row['id']!=='fitness'){
            $state=vp3_specialist_management_update_v1($pdo,current_user(),$row['id'],$state['revision'],['enabled'=>true]);
        }
    }
    foreach(['ai_chat_requests_per_minute'=>'120','ai_active_provider'=>'anthropic','ai_anthropic_model'=>'claude-haiku-4-5','ai_openai_model'=>'gpt-5.4-mini',
        'ai_anthropic_enabled'=>'1','ai_openai_enabled'=>'1','ai_openai_api_key'=>ai_encrypt_secret('fixture-openai'),
        'ai_anthropic_api_key'=>ai_encrypt_secret('fixture-rejected')] as $key=>$value)save_setting($key,$value);
}

function fixture_chat(PDO $pdo,array $user,array $payload):array{
    $query=$payload['message'];
    $pin=$payload['chat_model_v1']??null;
    $context=['service'=>'conversation','background'=>false,'agent_id'=>0,'conversation_id'=>15,'complexity'=>ai_v100_complexity($query)];
    if($pin!==null)$context+=vp3_chat_choice_v1($pdo,$user,0,$pin,null);
    $plan=vp3_agent_runtime_plan_v420($pdo,$user,0,'chat',$context);
    if($plan['blocked'])return ['ok'=>false,'reason'=>$plan['route_reason']];
    if($plan['try_homeserver']&&$plan['home']['supported']){
        $reply=homeserver_agent_v025_chat($user,$query,15,[],[],null,[],$plan['homeserver_cloud_allowed'],true,[],$context['chat_local_v1']??null);
        return ['ok'=>!empty($reply['answer']),'answer'=>$reply['answer']??''];
    }
    if($plan['route']!=='vp3_cloud')throw new LogicException('Unexpected route');
    $reply=ai_v100_with_service_context($context,fn()=>ai_generate_chat_response($query,[],[],$user,'main_ai'));
    return ['ok'=>!empty($reply['ok'])&&!empty($reply['answer']),'answer'=>$reply['answer']??'','reason'=>$reply['failure_code']??null];
}
function fixture_worker(PDO $pdo,array $user,string $protocol):array{
    $answer=vp3_initiative_infer_v1($pdo,$user,0,'Prepare a brief.',$protocol,false,null,['background'=>true]);
    return ['ok'=>$answer==='{"jobs":[]}'];
}

function fixture_specialists(PDO $pdo,array $user):array{
    $specialists=[];
    foreach(vp3_specialist_catalog_v1() as $id=>$row){
        if($id==='fitness')continue;
        $runtime=Vp3SpecialistRuntimeV1::begin($pdo,$user,$id);
        $answer=vp3_initiative_infer_v1($pdo,$user,0,'Prepare a brief.','vp3.initiative-draft.v1',false,null,
            ['background'=>false,'_specialist_runtime'=>$runtime]);
        if($answer!=='{"jobs":[]}'||$GLOBALS['vp3_initiative_inference_last_v1']['specialist_receipt']!==$runtime->receipt())
            throw new LogicException('Incorrect specialist receipt for '.$id);
        $specialists[]=$id;
    }
    return ['specialists'=>$specialists];
}

if(PHP_SAPI==='cli'){
    $action=$argv[1]??'';
    $out=match($action){
        'init'=>fixture_initialize($pdo),
        'online','offline'=>save_setting('fixture_home',$action),
        'homeserver_only','vp3_cloud','auto'=>$pdo->prepare('UPDATE agent_compute_overrides SET preference=?')->execute([$action]),
        'private_account'=>$pdo->exec("UPDATE agent_compute_preferences SET preference='homeserver_only';UPDATE agent_compute_overrides SET preference='inherit'"),
        'single_provider'=>vp3_ai_service_save_route_v1($pdo,'conversation',['provider'=>'anthropic','model'=>'claude-haiku-4-5'],null),
        'inherit'=>vp3_ai_service_save_route_v1($pdo,'conversation',null,null),
        'rotate'=>save_setting('ai_anthropic_api_key',ai_encrypt_secret('fixture-anthropic')),
        'status'=>['chat'=>vp3_auto_cloud_status_v1($pdo,1,'conversation'),'worker'=>vp3_auto_cloud_status_v1($pdo,1,'initiative')],
        'specialists'=>fixture_specialists($pdo,$user),
        'worker'=>fixture_worker($pdo,$user,'vp3.initiative-plan.v1'),
        'research'=>fixture_worker($pdo,$user,'vp3.topic-research.v1'),
        'ledger'=>['rows'=>$pdo->query('SELECT provider,service_key,service_stage,service_status,is_background,specialist_key FROM ai_execution_ledger ORDER BY id')->fetchAll()],
    };
}else{
    $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
    if($path==='/'){
        header('Content-Type: text/html; charset=utf-8');
        echo <<<'HTML'
<!doctype html><meta charset="utf-8">
<div data-chat-model-owner="1" hidden><button id="select">Automatic</button></div>
<div class="chat-app"><aside class="chat-sidebar"><button id="newChatButton">New</button><div id="chatHistory"></div></aside>
<main class="chat-main"><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
<div class="chat-composer-shell" id="chatComposerShell"><form id="chatForm" class="chat-composer">
<textarea id="chatInput"></textarea><button id="sendChatButton">Send</button>
</form></div></main></div>
<script>
window.VP3_COGNITIVE_PRESENTATION_V510={agentId:0,csrf:'fixture',connections:{owner:1,url:'/models',inventory:'/inventory'}};
window.STONEFELLOW_CHAT={userId:1,agentId:0,endpoint:'/api/chat.php',csrf:'fixture',initialView:'chat',initialConversationId:15};
</script>
<script src="/chat.js"></script><script src="/chat-model-picker-v1.js"></script>
HTML;
        exit;
    }
    if(in_array($path,['/chat.js','/chat-model-picker-v1.js'],true)){
        header('Content-Type: text/javascript');
        readfile(dirname(__DIR__,2).$path);exit;
    }
    if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(404);exit;}
    header('Content-Type: application/json');
    if($path==='/models'){
        $out=['ok'=>true,'owner'=>1,'agent'=>0,'pref'=>agent_compute_v023_override($pdo,1,0),
            'home'=>['inventory'=>home_online(),'connected'=>home_online(),'state'=>'Offline'],
            'cloud'=>vp3_chat_cloud_choices_v1($pdo,$user,vp3_ai_service_policy_v1($pdo,$user,'conversation'))];
    }elseif($path==='/inventory'&&home_online()){
        $view=['state'=>'reported','models'=>[['model'=>'local:8b'],['model'=>'local:3b']]];
        $out=['ok'=>true,'inventory'=>$view+['chat_models'=>vp3_chat_local_choices_v1(homeserver_https_v1300_session(1),$view,array_column($view['models'],'model'))]];
    }elseif($path==='/api/chat.php'){
        $payload=json_decode(file_get_contents('php://input'),true,16,JSON_THROW_ON_ERROR);
        $out=['ok'=>true,'conversations'=>[],'messages'=>[],'updates'=>[]];
        if($payload['action']==='send'){
            try{
                $id=random_int(1000,900000);
                $out=fixture_chat($pdo,$user,$payload)+['conversation_id'=>15,'user_message_id'=>$id,'assistant_message_id'=>$id+1];
            }catch(RuntimeException $e){
                if(!in_array($e->getCode(),[403,409],true))throw $e;
                $out=['ok'=>false,'code'=>$e->getCode()];
            }
        }
    }else{http_response_code(404);exit;}
}
echo json_encode((is_array($out)?$out:[])+['calls'=>$calls,'debits'=>$debits],JSON_THROW_ON_ERROR);
