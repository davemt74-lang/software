<?php
declare(strict_types=1);

// The relay, account secrets and external providers are offline in this test.
foreach(['homeserver-https-relay-v1300','homeserver-vp3','ddd-connections-v1','agent-chat-model-v1',
    'agent-compute-v020','agent-compute-v023','agent-runtime-routing-v420','ai-gateway-v031',
    'homeserver-agent-v025','ai-runtime-v100'] as $module)require_once __DIR__.'/../includes/'.$module.'.php';
function db():PDO{return $GLOBALS['pdo'];}
function url(string $path):string{return '/demo'.$path;}
function has_permission(string $key,array $user):bool{return true;}
function subscription_has_entitlement(array $user,string $feature):bool{return $GLOBALS['entitled'];}
function ai_cloud_account_route():array{return ['route'=>$GLOBALS['funding']];}
function ai_provider_configuration_failure(string $provider):?array{return $provider==='anthropic'?['failure'=>true]:null;}
function ai_model_catalog():array{return ['openai'=>['cloud-a'=>'Cloud A','cloud-b'=>'Cloud B'],'anthropic'=>['cloud-c'=>'Cloud C']];}
function vp3_user_llm_v1_saved_key(PDO $pdo,int $owner,string $provider):string{return $provider==='anthropic'?'fixture-key':'';}
function subscription_ai_balance():array{return ['remaining'=>$GLOBALS['remaining']];}
function homeserver_capability_v024_raw(int $owner):array{return json_decode(homeserver_https_v1300_session($owner)['capabilities_json'],true);}
function homeserver_capability_v024_string_list(array $values):array{return $values;}
function homeserver_capability_v024_registry():array{return [];}
function homeserver_capability_v024_resolve():array{return ['supported'=>true,'ready'=>true];}
function homeserver_agent_v018_credentials():array{return ['transport'=>'vp3_https'];}
function homeserver_agent_v018_set_last_attempt(array $event):void{}
function homeserver_agent_v018_execute(int $owner,array $credentials,array $payload):array{
    $GLOBALS['sent']=$payload;
    return ['result'=>$GLOBALS['receipt']+['reply'=>'Fixture answer','provider'=>'ollama','model'=>'local:8b','requested_provider'=>'ollama','requested_model'=>'local:8b',
        'fallback'=>false,'cloud_tokens_debited'=>0,'compute_source'=>'homeserver_local','stateless'=>true,'tools_enabled'=>false,
        'usage'=>['prompt_tokens'=>1,'completion_tokens'=>2,'total_tokens'=>3],
        'chat_model_v1'=>'local:8b']];
}
function expect_model(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
function reject_model(callable $work,int $code,string $label):void{
    try{$work();}catch(RuntimeException $e){expect_model($e->getCode()===$code,$label.' '.$e->getMessage());return;}
    throw new RuntimeException('Unexpected success: '.$label);
}

$checks=0;$entitled=true;$funding='system';$remaining=500;$user=['id'=>1];$receipt=[];
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT);
    CREATE TABLE agent_compute_preferences(user_id INTEGER,preference TEXT);
    CREATE TABLE agent_compute_overrides(user_id INTEGER,agent_id INTEGER,preference TEXT);
    CREATE TABLE homeserver_https_sessions(user_id INTEGER,device_id TEXT,session_token_hash TEXT,status TEXT,installed_version TEXT,capabilities_json TEXT,last_seen_at TEXT);
    CREATE TABLE homeserver_connections(user_id INTEGER,status TEXT,device_id,relay_token_enc,homeserver_token_enc,pending_request_id,
        pending_claim_token_enc,pending_code,installed_version,last_seen_at,last_checked_at,last_error,capabilities_json);
    CREATE TABLE homeserver_releases(id INTEGER,channel TEXT,version TEXT,is_published INTEGER,is_latest INTEGER,published_at TEXT,
        release_notes,portable_name,portable_path,portable_sha256,portable_size,installer_name,installer_path,installer_sha256,installer_size,created_by_user_id);
    INSERT INTO homeserver_releases(id,channel,version,is_published,is_latest,published_at) VALUES(1,'stable','1.0.1',1,1,'2026-11-01'),(2,'stable','1.0.2',0,1,'2026-11-02'),(3,'beta','1.1.0',1,1,'2026-11-03')");
$caps=['features'=>['agent.chat','agent.delegation.v1'],'inference'=>['available'=>true]];
$pdo->prepare("INSERT INTO homeserver_https_sessions VALUES(1,'device-a',?,'active','1.0.0',?,?)")
    ->execute([hash('sha256','fixture'),json_encode($caps),gmdate('Y-m-d H:i:s')]);
$pdo->exec("INSERT INTO homeserver_connections (user_id,status,device_id,homeserver_token_enc) VALUES(1,'paired','device-a','fixture-credential')");
$home=vp3_ddd_home_v1($pdo,1);
expect_model($home['connected']&&$home['inventory']&&$home['update']==='Update available'&&$home['latest']==='1.0.1','Only published stable releases count');
expect_model(!str_contains(json_encode($home),'device-a')&&!str_contains(json_encode($home),'token'),'Exclude private pairing details');
expect_model(vp3_ddd_home_v1($pdo,2)['state']==='Not paired','Owner boundary');
$session=homeserver_https_v1300_session(1);
$view=['state'=>'reported','models'=>[['model'=>'local:8b'],['model'=>'other:cloud']]];
$models=vp3_chat_local_choices_v1($session,$view,['missing','other:cloud','local:8b','local:8b']);
expect_model(array_column($models,'model')===['local:8b'],'Require installed, non-hosted, unique models');
expect_model(vp3_chat_local_choices_v1($session,$view,null)===null,'Legacy inventory requires an update');
$local=['owner'=>1,'agent'=>0,'route'=>'homeserver']+$models[0];
$context=['service'=>'conversation'];
$choice=fn($value)=>vp3_chat_choice_v1($pdo,$user,0,$value,null);
$localContext=$context+$choice($local);
$plan=fn(array $ctx)=>vp3_agent_runtime_plan_v420($pdo,$user,0,'chat',$ctx);
$pdo->beginTransaction();
$localPlan=$plan($localContext);
expect_model($localPlan['try_homeserver']&&!$localPlan['allow_vp3_fallback']&&!$localPlan['homeserver_cloud_allowed'],'Selected local reply prohibits Cloud');
foreach([['owner'=>2,403],['agent'=>5,403],['proof'=>'bad',409],['model'=>'local:9b',409]] as $variant){
    $code=$variant[0];unset($variant[0]);reject_model(fn()=>$choice($variant+$local),$code,'Reject changed model, owner, agent or proof');
}
reject_model(fn()=>vp3_chat_choice_v1($pdo,$user,0,$local,['id'=>7]),403,'Participant cannot inherit a private selection');
$reply=fn()=>homeserver_agent_v025_chat($user,'Hi',7,[],[],null,[],false,true,[],$localContext['chat_local_v1']);
expect_model($reply()['answer']==='Fixture answer'&&$sent['cloud_allowed']===false&&$sent['chat_model_v1']==='local:8b','Exact local receipt');
foreach([['model'=>'unknown'],['provider'=>'other'],['chat_model_v1'=>null],['compute_source'=>'vp3_cloud'],['cloud_tokens_debited'=>1],['fallback'=>true],['requested_model'=>'wrong'],['usage'=>[]]] as $receipt)
    reject_model($reply,409,'Reject incorrect model receipt');
$receipt=[];
$policy=vp3_ai_service_policy_v1($pdo,$user,'conversation');
$options=vp3_chat_cloud_choices_v1($pdo,$user,$policy);
expect_model(array_column($options,'model')===['cloud-a','cloud-b'],'Only configured providers are offered');
$cloud=['owner'=>1,'agent'=>0,'route'=>'vp3_cloud','model'=>'cloud-b','provider'=>'openai','funding'=>'system'];
$cloudContext=$context+$choice($cloud);$cloudPlan=$plan($cloudContext);
expect_model(!$cloudPlan['try_homeserver']&&$cloudPlan['route']==='vp3_cloud'&&!$cloudPlan['blocked'],'Explicit Cloud bypasses a ready HomeServer');
$targets=ai_v100_service_targets(ai_v100_service_policy($pdo,$user,$cloudContext),'system','anthropic',['ignored']);
expect_model($targets===[['provider'=>'openai','model'=>'cloud-b','funding'=>'system']],'One authorized exact Cloud model, no silent fallback');
expect_model($plan($context)['try_homeserver'],'Automatic routing unchanged');
$remaining=0;expect_model($plan($cloudContext)['blocked'],'Zero Cloud balance blocks selection');$remaining=500;
$funding='own_key';
reject_model(fn()=>ai_v100_service_policy($pdo,$user,$cloudContext),409,'Funding change rechecked before provider setup');
expect_model(array_column(vp3_chat_cloud_choices_v1($pdo,$user,$policy),'model')===['cloud-c'],'Personal keys limit model choices');
$funding='system';$entitled=false;
reject_model(fn()=>$choice($cloud),409,'Account entitlement enforced');
$entitled=true;
$pdo->exec("INSERT INTO agent_compute_preferences VALUES(1,'homeserver_only')");
reject_model(fn()=>$plan($cloudContext),403,'Cloud selection cannot override HomeServer only');
$pdo->exec("UPDATE agent_compute_preferences SET preference='vp3_cloud'");
reject_model(fn()=>$plan($localContext),403,'Local selection cannot override Cloud only');
$pdo->exec("UPDATE homeserver_https_sessions SET session_token_hash='changed',installed_version='1.0.1'");
reject_model(fn()=>$choice($local),409,'Repaired session rejects previous proof');
expect_model(vp3_ddd_home_v1($pdo,1)['update']==='Up to date','Release match');
$pdo->prepare("UPDATE homeserver_https_sessions SET last_seen_at=?,session_token_hash=?")->execute([gmdate('Y-m-d H:i:s',time()-45),$session['session_token_hash']]);
expect_model(vp3_ddd_home_v1($pdo,1)['state']==='Offline','Stale server no longer shown as connected');
reject_model(fn()=>$choice($local),409,'Expired heartbeat');
$pdo->rollBack();
echo "AGENT_CHAT_MODEL_V1=PASS checks=$checks\n";
