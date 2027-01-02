<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
// An isolated ledger and no provider transport. Validate both missing and
// positive evidence. This cannot establish that a hosted key is working.
require_once __DIR__.'/../includes/agent-initiative-runtime-v1.php';
require_once __DIR__.'/../includes/agent-route-proof-v1.php';
require_once __DIR__.'/../includes/ai-service-policy-v1.php';
function ai_model_catalog():array{return ['openai'=>['mock-model'=>'First'],'anthropic'=>['second-model'=>'Second']];}
function setting(string $key,mixed $default=''):mixed{return $GLOBALS['rotation'][$key]??$default;}
function ai_v100_service_policy(PDO $db,array $user,array $context):array{
    if(!empty($GLOBALS['inherit']))return ['enabled'=>true,'configured'=>false,'service'=>'initiative',
        'allowed_models'=>$GLOBALS['allowed_models']??null];
    return ['enabled'=>true,'configured'=>true,'primary'=>['provider'=>'openai','model'=>'mock-model'],
        'fallback'=>['provider'=>'openai','model'=>'alternate']];
}
function ai_v100_service_targets(array $service,string $funding,string $provider,array $models):array{
    if(empty($service['configured'])){
        $rows=[];
        foreach($models as $model){
            $target=compact('provider','model','funding');
            if(vp3_ai_service_target_allowed_v1($service,$target))$rows[]=$target;
        }
        return $rows;
    }
    return [$service['primary']+['funding'=>$funding],$service['fallback']+['funding'=>$funding]];
}
function ok30(bool $ok,string $case):void{
    if(!$ok)throw new RuntimeException($case);
    ++$GLOBALS['total'];
}
$total=0;$now=time();
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE agent_workflow_receipts(id INTEGER PRIMARY KEY,owner_user_id INT,run_id INT,action_id INT,attempt_no INT,
            status TEXT,error_class TEXT,result_json TEXT,created_at TEXT,executor TEXT);
    CREATE TABLE agent_workflow_actions(id INTEGER PRIMARY KEY,owner_user_id INT,run_id INT,sequence_no INT,status TEXT,
            attempt_count INT,capability_key TEXT,result_json TEXT,execution_target TEXT);
    CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,run_id INT,user_id INT,agent_id INT,conversation_id INT,
            service_key TEXT,service_job_key TEXT,service_stage TEXT,service_status TEXT,credential_source TEXT,
            provider TEXT,model TEXT,created_at TEXT,is_background INT,service_attempt_key TEXT);
    CREATE TABLE chat_messages(id INT,conversation_id INT,role TEXT,user_id INT,context_json TEXT);
    CREATE TABLE chat_conversations(id INT,user_id INT,user_agent_id INT,is_shared INT);
    CREATE TABLE user_llm_preferences(user_id INT,route TEXT,provider TEXT);
    CREATE TABLE user_llm_credentials(user_id INT,provider TEXT,model TEXT,updated_at TEXT);
    CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT);
    INSERT INTO chat_conversations VALUES(50,5,6,0);");
$policy=['owner_user_id'=>5,'agent_id'=>6,'conversation_id'=>50,'revision'=>str_repeat('a',32),'enabled'=>true];
$user=['id'=>5];$health=['route'=>'vp3_cloud','execution_ready'=>true];
$run=['id'=>33,'goal'=>json_encode(['binding'=>$policy]),'capability_key'=>'initiative.prepare','owner_user_id'=>5,'agent_id'=>6,
    'execution_target'=>'cloud','source_kind'=>'agent_initiative','status'=>'completed'];
$proof=static fn(array $override=[],array $state=[],int $delay=0)=>vp3_background_route_proof_v1(
    $db,$user,6,$policy,$now+$delay,$state+$health,[$override+$run]);
ok30($proof()['status']==='unverified'&&array_sum($proof()['failures'])===0,'Zero rejections never prove recovery');
$store=$db->prepare('INSERT INTO settings VALUES (?,?)');
$store->execute(['vp3_route_last_5_conversation',json_encode(['provider'=>'openai','result'=>'success',
    'switched'=>true,'at'=>$now-3,'key'=>'SECRET','message'=>'SECRET'])]);
$store->execute(['vp3_route_last_5_initiative',json_encode(['provider'=>'anthropic','result'=>'auth',
    'at'=>$now-25,'until'=>$now+120,'fingerprint'=>'SECRET'])]);
$store->execute(['vp3_route_last_7_initiative',json_encode(['provider'=>'openai','result'=>'success','at'=>$now])]);
$pending=$proof([],['reason'=>'route_check_required','route'=>'none','execution_ready'=>false]);
ok30($pending['selected_route']==='pending'&&!$pending['saved'],'A deferred route check reports no live result');
ok30($pending['cloud_policy']===['mode'=>'configured','primary'=>'openai','fallback'=>'openai'],'Expose only policy slots');
ok30($pending['account_cloud_history']['conversation']['switched']&&
    $pending['account_cloud_history']['initiative']['result']==='auth'&&
    $pending['account_cloud_history']['initiative']['until']===$now+120&&
    !str_contains(json_encode($pending),'SECRET'),'Only this owner’s bounded attempt history');
ok30($proof()['status']==='unverified'&&!$proof()['saved'],'An account success cannot prove this Chat recovered');
ok30(!isset(vp3_background_route_proof_v1($db,$user,7,$policy,$now,$health,[])['account_cloud_history']),
    'Wrong agent binding suppresses account history');
$faults=[
    ['credential',['status'=>401]],['billing',['status'=>402]],['access',['status'=>403]],['model',['status'=>404]],
    ['quota',['quota_exhausted'=>true]],['rate_limit',['status'=>429]],['other',['status'=>500]],
    ['billing',['status'=>400,'provider'=>'anthropic','failure_code'=>'anthropic_credit_balance_low']],
    ['configuration',['status'=>400,'failure_code'=>'credential_empty']],
];
$failed=$db->prepare("INSERT INTO agent_workflow_receipts VALUES(?,5,33,17,?,'failed',?,?,?,'cloud')");
$db->exec("INSERT INTO agent_workflow_actions VALUES(17,5,33,1,'completed',10,'initiative.prepare',NULL,'cloud')");
foreach($faults as $i=>[$category,$raw]){
    $error=vp3_initiative_provider_failure_v1($raw);
    $reason=vp3_initiative_failure_reason_v1($error);
    $diagnostic=['model_diagnostic'=>$error->diagnostic??null];
    ok30(vp3_background_failure_v1($reason,$diagnostic)===$category,"Distinct $category cause");
    $failed->execute([$i+1,$i+1,$reason,json_encode($diagnostic),gmdate('Y-m-d H:i:s',$now-100)]);
}
$fail=$proof();
ok30($fail['status']==='failure'&&$fail['failures']['billing']===2&&array_sum($fail['failures'])===9,'Saved failure counts');
$body=agent_workflow_public_json_v1400(json_encode(['model_provider'=>'openai','key_source'=>'installation',
    'model_attempt_ref'=>vp3_background_attempt_ref_v1(5,33,8),'initiative_delivery'=>'delivered',
    'initiative_message_id'=>40,'initiative_draft'=>'PRIVATE']),true);
$persist=static function(array $body)use($db,$now){
    $json=json_encode($body);
    $db->prepare('UPDATE agent_workflow_actions SET result_json=?')->execute([$json]);
    $db->prepare("INSERT OR REPLACE INTO agent_workflow_receipts VALUES(10,5,33,17,10,'completed','',?,?,'cloud')")
        ->execute([$json,gmdate('Y-m-d H:i:s',$now-10)]);
};
$persist($body);
ok30(!$proof()['saved'],'Without a matching service ledger no response can be verified');
$db->prepare("INSERT INTO ai_execution_ledger VALUES(8,33,5,6,50,'initiative',?,'vp3.initiative-draft.v1','completed',
    'system','openai','mock-model',?,1,'synthetic')")->execute([hash('sha256','run:33'),gmdate('Y-m-d H:i:s',$now-15)]);
ok30($proof()['status']==='verified'&&$proof()['saved']&&$proof()['delivery']==='unverified','Matching response proves a save only');
$db->prepare("INSERT INTO chat_messages VALUES(40,50,'assistant',NULL,?)")
    ->execute([json_encode(['source'=>'agent_initiative','initiative_run_id'=>33])]);
$success=$proof();
$pending=$proof([],['reason'=>'route_check_required','route'=>'none','execution_ready'=>false]);
ok30(!$pending['saved']&&$pending['prior_cloud_response']['provider']==='openai'
    &&$pending['prior_cloud_response']['operation_ref']===$success['operation_ref'],
    'A prior response is visible while the live route awaits verification');
ok30($success['delivery']==='posted'&&$success['operation_ref']===vp3_job_operation_v30(5,33,17)
    &&!str_contains(json_encode($success),'PRIVATE')&&!str_contains(json_encode($success),'mock-model'),'Exact private display chain and safe projection');
$db->beginTransaction();
$db->exec("UPDATE ai_execution_ledger SET model='alternate'");
ok30($proof()['status']==='fallback','An authorized fallback does not verify the primary target');
$db->rollBack();
$inherit=true;
ok30($proof()['cloud_policy']===['mode'=>'inherit']&&$proof()['saved'],'Inherited service response');
$db->beginTransaction();
$db->exec("UPDATE ai_execution_ledger SET provider='anthropic',model='second-model'");
$persist(['model_provider'=>'anthropic']+$body);
ok30($proof()['saved']&&$proof()['provider']==='anthropic','Inherited cross-provider response verified by the ledger');
$allowed_models=['openai:mock-model'];
ok30(!$proof()['saved'],'A service restriction invalidates inherited proof');
unset($allowed_models);
$db->exec("UPDATE ai_execution_ledger SET model='unknown'");
ok30(!$proof()['saved'],'An unregistered model cannot verify an inherited route');
$db->rollBack();
$inherit=false;
$db->beginTransaction();
$db->exec('UPDATE chat_conversations SET is_shared=1');
ok30($proof()['delivery']==='unverified','Only the exact private Chat proves delivery');
$db->rollBack();
$db->exec("CREATE TABLE agent_workflow_runs(id INT,goal TEXT,capability_key TEXT,owner_user_id INT,
    agent_id INT,execution_target TEXT,source_kind TEXT,status TEXT,updated_at TEXT)");
$db->prepare('INSERT INTO agent_workflow_runs VALUES(?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)')->execute(array_values($run));
$busy=vp3_background_route_proof_v1($db,$user,6,$policy,$now,$health,array_fill(0,25,['status'=>'approved']));
ok30($busy===$success,'A page full of queued jobs cannot hide a completed response');
foreach(['is_background=0','agent_id=8','user_id=42','conversation_id=51','id=9','run_id=30',"service_status='rejected'",
    "service_key='conversation'","service_job_key='other'","provider='anthropic'","model='wrong-model'",
    "credential_source='own_key'","service_stage='vp3.initiative-plan.v1'",'service_attempt_key=NULL'] as $mutation){
    $db->beginTransaction();
    $db->exec("UPDATE ai_execution_ledger SET $mutation");
    ok30(!$proof()['saved'],"Ignore $mutation");
    $db->rollBack();
}
foreach(['owner_user_id'=>12,'agent_id'=>18,'goal'=>'{}','status'=>'failed','source_kind'=>'other'] as $key=>$value)
    ok30(!$proof([$key=>$value])['saved'],"Ignore wrong $key");
ok30($proof([],['route'=>'homeserver'])['status']==='blocked'&&!$proof([],['execution_ready'=>false])['saved'],'No implied fallback health');
ok30($proof([],[],2701)['status']==='stale','Expired proof');
$rotation['ai_openai_changed_epoch']=$now-5;
ok30(!$proof()['saved'],'A new system key needs a fresh receipt');
$db->exec("INSERT INTO user_llm_preferences VALUES(5,'own_key','openai');
    INSERT INTO user_llm_credentials VALUES(5,'openai','mock-model',datetime('now','-1 hour'));
    UPDATE ai_execution_ledger SET credential_source='own_key'");
$persist(['key_source'=>'account']+$body);
ok30($proof()['saved'],'Account route proof');
$db->exec("UPDATE user_llm_credentials SET updated_at=CURRENT_TIMESTAMP");
ok30(!$proof()['saved'],'Changed account key invalidates proof');
$db->exec("UPDATE user_llm_credentials SET updated_at=datetime('now','-1 hour');
    UPDATE chat_messages SET context_json='{}'");
ok30($proof()['delivery']==='unverified','A missing Chat link must not verify delivery');
$db->exec("UPDATE agent_workflow_actions SET result_json='{}'");
ok30(!$proof()['saved'],'Receipt mismatch');
echo "PROVIDER_PROOF_V30=PASS $total synthetic checks\n";
