<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/agent-tool-json-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-cloud-job-v1.php';

function planner_check(bool $ok,string $message):void{
    if(!$ok)throw new RuntimeException($message);
    echo "PASS $message\n";
}
function vp3_agent_runtime_plan_v420(PDO $db,array $user,int $agent,string $surface,array $service):array{
    if($user['id']!==1||$agent!==7||$surface!=='chat'||$service['conversation_id']!==22)throw new LogicException('Incorrect scope.');
    $GLOBALS['planned']=$service;
    return $GLOBALS['plan'];
}
function homeserver_profile_v235_supported(int $owner):bool{return $owner===1&&$GLOBALS['safe'];}
function homeserver_execution_v230_execute(int $owner,string $op,array $payload,?callable $fallback,bool $transient):array{
    $GLOBALS['calls'][]='home';
    if(!$transient||$op!=='agent.infer.local'||$fallback!==null||array_column($payload['messages'],'role')!==['system','user'])
        throw new LogicException('Wrong local contract.');
    if(!empty($GLOBALS['interrupted']))throw new RuntimeException('Lost response.');
    return ['result'=>['stateless'=>true,'tools_enabled'=>false,'compute_source'=>'homeserver_local',
        'cloud_tokens_debited'=>0,'reply'=>'{"operation":"none"}']];
}
function ai_generate_chat_response(string $prompt,array $history,array $context,array $user,string $scope,array $control):array{
    $service=ai_v100_service_context();
    if($service!==$GLOBALS['planned']||isset($service['chat_target_v1'])||$history||$context||$service['service']!=='conversation'
        ||$control['protocol']!==$service['stage']||$service['background']!==false)throw new LogicException('Wrong service binding.');
    $GLOBALS['calls'][]='cloud';
    return ['ok'=>true,'answer'=>'{"operation":"none"}'];
}
$db=new PDO('sqlite::memory:');
$db->exec('CREATE TABLE chat_conversations(id INTEGER,user_id INTEGER,user_agent_id INTEGER);
    INSERT INTO chat_conversations VALUES (22,1,7),(23,2,7),(24,1,8)');
$user=['id'=>1];
$home=['route'=>'homeserver','effective_preference'=>'auto','allow_vp3_fallback'=>true,
    'home'=>['supported'=>true,'cloud_allowed'=>true],'cloud'=>['ready'=>true]];
$outer=['service'=>'conversation','chat_target_v1'=>['provider'=>'manual']];
ai_v100_service_context($outer);
foreach(['vp3.reminder-plan.v1','vp3.operator-followthrough-plan.v1'] as $protocol){
    $run=static fn(int $id=22)=>vp3_private_chat_plan_v1($db,$user,7,$id,'chat:111',$protocol,'private input');
    $calls=[];$safe=true;$interrupted=false;$plan=$home;
    planner_check(!$run(23)['ok']&&!$run(24)['ok']&&!$run(25)['ok']&&!$calls,'Invalid owners, Agents and missing chats fail before dispatch');
    planner_check($run()['ok']&&$calls===['home'],'Ready stateless local model receives the task');
    $interrupted=true;
    planner_check(!$run()['ok']&&$calls===['home','home'],'An ambiguous local outcome is never replayed');
    $safe=false;
    planner_check($run()['ok']&&$calls===['home','home','cloud']&&ai_v100_service_context()===$outer,
        'Missing local capability uses the permitted metered Cloud service without inheriting the reply pin');
    $plan['home']['cloud_allowed']=false;
    planner_check(!$run()['ok']&&count($calls)===3,'Private scope blocks Cloud');
    $plan['effective_preference']='homeserver_only';
    planner_check(!$run()['ok']&&count($calls)===3,'Local-only cannot fall through');
}
$job=['stage'=>'mission_analysis','agent_id'=>7,'conversation_id'=>22,'background'=>true];
$dispatch=static fn()=>ai_v100_service_context();
$plan=$home;
planner_check(vp3_specialist_cloud_job_v1($db,$user,$job,$dispatch)===['service'=>'initiative']+$job
    &&ai_v100_service_context()===$outer,'A permitted Cloud Mission receives the exact Initiative job, independent of open Chat');
$plan['effective_preference']='homeserver_only';
try{vp3_specialist_cloud_job_v1($db,$user,$job,$dispatch);throw new LogicException('Private Mission was sent to Cloud.');}
catch(DomainException $e){planner_check($e->getCode()===503,'A Cloud-only Mission cannot override a private Agent');}
