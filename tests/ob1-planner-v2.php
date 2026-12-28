<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'||!in_array($argv[1]??null,['--open','--closed'],true))exit(64);
$mode=substr($argv[1],2);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
foreach(['review-decisions-v8','owner-decisions-v6','discovery-learning-v1','initiative-style-v2'] as $module)
    require_once dirname(__DIR__).'/includes/agent-'.$module.'.php';
vp3_role_install_v3($pdo);
vp3_owner_install_v6($pdo);
$pdo->exec("ALTER TABLE users ADD COLUMN role TEXT");
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
if($mode==='closed')$pdo->exec('DELETE FROM agent_activity_state');
$binding=vp3_initiative_policy_v1($one,17);
vp3_agent_memory_scope_set_current_v410(1,17);
$ids=array_keys(vp3_specialist_catalog_v1());
foreach($ids as $id)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
$access=vp3_specialist_cycle_access_v1($pdo,$one);
$rules=vp3_coordination_rules_v1($pdo,$one,17);
$pdo->exec('CREATE TABLE agent_personal_settings_v1(owner_user_id INTEGER,agent_id INTEGER,specialist TEXT,setting_name TEXT,body_json TEXT)');
$scope=hash('sha256',json_encode([$binding['revision'],1,17,170],JSON_THROW_ON_ERROR));
$body=vp3_response_initial_v1(vp3_response_stamp_v1($scope,$access['tasks']));
$body['style']='next';
$pdo->prepare("INSERT INTO agent_personal_settings_v1 VALUES (1,17,'tasks','response_learning',?)")->execute([json_encode($body)]);
$fixture=function(int $id)use($taskInsert):void{
    $taskInsert->execute([$id,1,17,"Review record $id","planner-$id",json_encode(['task_status'=>'open','due_at'=>gmdate('Y-m-d H:i:s',time()-60)])]);
};
$fixture(1101);$fixture(1102);
$run=scope_make_plan($one,17,'Private plan fixture');
$job=static fn($ref)=>['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],'focus'=>'Prepare one private step','report'=>false];
$model=static function(string $json,string $protocol)use($job):string{
    $request=json_decode($json,true,32,JSON_THROW_ON_ERROR);
    $GLOBALS['requests'][]=$request;
    if(!isset($request['source_repair']))return json_encode(['jobs'=>[$job('PRIVATE_MISSING_REF')],
        'role_reviews'=>['tasks'=>['routine','unchanged','default','wait','hold','task:1002',null]]]);
    return json_encode(['jobs'=>array_map($job,['task:1002','task:1101','task:1102'])]);
};
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),$model,allowDelivery:false);
$review=vp3_review_latest_v8($pdo,$one,$binding,$access,$rules['revision'],['run'=>$run]);
$groups=[];
$check=static function(string $group,bool $ok,string $message)use(&$groups):void{
    scope_check($ok,$message);
    $groups[$group]=($groups[$group]??0)+1;
};
$task=$review['tasks'];$runs=$task['assignment_runs'];
$check('repair',$result['ok']&&count($requests)===2&&isset($requests[1]['source_repair']),'One bounded retry after an invented source');
$check('repair',!str_contains(json_encode($requests[1]),'PRIVATE_MISSING_REF'),'Rejected data never enters the repair request');
$check('repair',str_contains($requests[1]['source_repair'],'role_reviews'),'Repair instructions retain the review requirement');
$check('repair',$task['preserved_holds']===1&&$task['repair_attempted'],'A prior validated hold survives a jobs-only repair');
$check('repair',!$task['decision_validated']&&$task['decision_status']==='missing','Missing replacement review cannot earn decision credit');
$check('repair',count($runs)===2&&count(array_unique($runs))===2,'Both unrelated work items proceed independently');
$check('repair',array_column($task['subject_outcomes'],'state')===['hold','queued','queued'],'Each reviewed subject has its own disposition');
$check('repair',array_column($task['subject_outcomes'],'run_id')===$runs,'Only admitted subjects carry the correct assignment run');
$goals=[];
foreach($runs as $child){
    $goals[]=json_decode($pdo->query("SELECT goal FROM agent_workflow_runs WHERE id=$child")->fetchColumn(),true);
}
$check('repair',array_column($goals,'primary')===['task:1101','task:1102']&&array_unique(array_column($goals,'ob1_assessment_run_id'))===[$run],
    'The exact held primary never reached the execution queue');
$held=vp3_review_vetoes_v2(['ob1'=>['source'=>'task:1102','next'=>'verify'],'tasks'=>['source'=>'task:1101','next'=>'prepare']]);
$check('repair',array_keys($held)===['ob1']&&!vp3_review_job_allowed_v8($job('task:1102'),$held)&&vp3_review_job_allowed_v8($job('task:1101'),$held),
    'OB1 verification protects its own subject without copying other approvals');
$check('repair',!isset(vp3_review_trace_safe_v2($task,false,[$runs[1]])['assignment_runs']),'A child missing from the parent receipt invalidates subject links');
$check('repair',!str_contains(json_encode($review),'task:')&&!str_contains(json_encode($review),'PRIVATE_'),'Restored diagnostics omit raw source references and rejected text');
$parallel=vp3_review_trace_v2(['planning'=>[]],[],[],['contract_mode'=>'full'],[],
    ['planning'=>[['calendar:event:1',5],['calendar:event:1',6]]])['planning'];
$parallel=vp3_review_trace_safe_v2($parallel+['outcome'=>'queued'],false,[5,6]);
$check('repair',array_column($parallel['subject_outcomes'],'subject')===[1,1]&&$parallel['assignment_runs']===[5,6],
    'Distinct admitted tools on one primary share a subject and retain both run IDs');
$private='{"response_kind":"private_preparation","evidence":{"source":"text"}}';
$protocol='vp3.initiative-draft.v1';
$runtime=Vp3SpecialistRuntimeV1::begin($pdo,$one,'tasks',true);
$style=static fn($owner,$policy,$worker,$prompt,$kind)=>vp3_initiative_style_prompt_v2($pdo,$owner,$policy,$worker,$prompt,$kind);
$cue=vp3_response_styles_v1('tasks')['next']['cue'];
$check('style',$task['learned_style']&&!$task['customized']&&$requests[0]['specialists']['tasks']['operating_outline']['private_response_style']===$cue,
    'An approved learned cue is distinct from owner-authored instructions');
$worker=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$runs[0]),static function($prompt,$kind)use(&$actual){
    $actual=json_decode($prompt,true);
    return '{"draft":"Review the selected task and check what remains open."}';
},allowDelivery:false);
$check('style',$worker['ok']&&($actual['private_response_style']??null)===$cue,'The assigned specialist receives its own approved cue at inference');
$check('style',!str_contains(json_encode($actual),$body['stamp'])&&!isset($actual['ratings']),'The private draft receives neither ratings nor management stamps');
$check('style',$style($one,$binding,Vp3SpecialistRuntimeV1::begin($pdo,$one,'planning',true),$private,$protocol)===$private,
    'A separate specialist cannot inherit this cue');
$check('style',$style($two,$binding,$runtime,$private,$protocol)===$private,'Other owners cannot inherit the cue');
$check('style',$style($one,['conversation_id'=>171]+$binding,$runtime,$private,$protocol)===$private,'A different conversation invalidates the learned cue');
$check('style',$style($one,$binding,$runtime,$private,'vp3.initiative-reply.v1')===$private,'Intent and dispatch protocols remain unchanged');
$mail='{"response_kind":"coordination_gmail_reply_draft"}';
$check('style',$style($one,$binding,$runtime,$mail,$protocol)===$mail,'Recipient-facing drafts cannot inherit private presentation cues');
$pdo->prepare('UPDATE agent_personal_settings_v1 SET body_json=?')->execute([json_encode(['paused'=>true]+$body)]);
$check('style',$style($one,$binding,$runtime,$private,$protocol)===$private,'Pausing learning takes effect before the next draft');
$pdo->prepare('UPDATE agent_personal_settings_v1 SET body_json=?')->execute([json_encode(['style'=>'PRIVATE_INJECTION']+$body)]);
$check('style',$style($one,$binding,$runtime,$private,$protocol)===$private,'Unknown style text cannot enter the prompt');
$pdo->prepare('UPDATE agent_personal_settings_v1 SET body_json=?')->execute([json_encode($body)]);
$roles=$proposals=$sources=$epochs=[];
foreach([...$ids,'ob1'] as $id){
    $ref='review:'.$id;
    $sources[$ref]=['ref'=>$ref,'specialist'=>$id,'revision'=>hash('sha256',$ref)];
    $proposals[$id]=['routine','new_fact','default','wait','review',$ref,null];
}
$roles=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],$sources,$ids,$epochs);
$make=static fn($items)=>['specialists'=>$items,'evidence'=>array_values($sources),'review_contract'=>vp3_review_contract_v8(vp3_review_inputs_v8($items,$sources,[]))];
$packet=$make($roles);
$decide=static function($packet,$proposals){
    [$rest,$checks]=vp3_review_split_v8(json_encode(['jobs'=>[],'role_reviews'=>$proposals]),$packet,null,null,$status);
    return [$rest,$checks,$status];
};
[,,$styleStatus]=$decide($packet,['tasks'=>['routine','preference','applied','wait','review','review:tasks',null]]);
$check('style',$styleStatus['tasks']==='validated','An actual learned preference can support an applied decision');
$check('style',!$packet['review_contract']['roles']['ob1']['customized'],'Packaged Main text does not count as customization');
$roles['ob1']['owner_soul_preferences']=['version'=>0,'text'=>'PRIVATE_LEGACY_OWNER'];
$roles['planning']['owner_soul_preferences']=['version'=>2,'text'=>'PRIVATE_OWNER'];
$ownerPacket=$make($roles);
$check('style',$ownerPacket['review_contract']['roles']['ob1']['customized']&&$ownerPacket['review_contract']['roles']['planning']['customized'],
    'Both a legacy Main preference and a versioned specialist preference count');
[$rest,$valid,$status]=$decide($packet,$proposals);
$check('decision',count($valid)===29&&array_unique(array_values($status))===['validated']&&$rest==='{"jobs":[]}',
    'Every specialist and OB1 receive a separate valid decision without creating jobs');
$bad=['planning'=>null,'tasks'=>['routine','new_fact','default','wait','invented',null,null],
    'gmail'=>['routine','preference','applied','wait','review','review:gmail',null],
    'research'=>['routine','new_fact','default','wait','review','review:gmail',null],
    'coding'=>['routine','new_fact','default','wait','review','review:coding','not-a-peer']];
[,,$badStatus]=$decide($packet,$bad);
foreach(['planning'=>'invalid_shape','tasks'=>'invalid_code','gmail'=>'invalid_preference','research'=>'invalid_source','coding'=>'invalid_peer','ob1'=>'missing'] as $id=>$reason)
    $check('decision',$badStatus[$id]===$reason,"Distinct decision status $reason");
$legacy='{"jobs":[]}';
[$legacyRest,$legacyReviews]=vp3_review_split_v8($legacy,$packet,null,null,$legacyStatus);
$check('decision',$legacyRest===$legacy&&!$legacyReviews&&count(array_filter($legacyStatus,fn($s)=>$s==='missing'))===29,
    'A legacy plan still parses with every missing decision explicitly marked');
$control=['surface'=>'tool_json','protocol'=>'vp3.initiative-plan.v1'];
$check('decision',ai_hosted_request_v2($legacy,[],$control,'simple')===[$legacy,3200]
    &&!str_contains(ai_system_prompt([],$one,$control),'Legacy jobs-only'),'Cloud receives a single structured contract with space for the roster');
$check('decision',ai_hosted_request_v2($legacy,[],null,'simple')===[ai_v100_current_message($legacy,[]),1400],'Ordinary Chat keeps its own message format and budget');
$compact=$packet;
$compact['review_contract']['criteria']['padding']=str_repeat('z',200001);
vp3_review_prompt_v8($compact);
$check('decision',vp3_review_mode_v2($compact)==='compact'&&count($compact['review_contract']['roles'])===29,'The compact request retains every role when criteria do not fit');
$omitted=$packet;
$omitted['review_contract']['instructions']=str_repeat('x',200001);
vp3_review_prompt_v8($omitted);
$omittedTrace=vp3_review_trace_v2($packet['review_contract']['roles'],[],[],['contract_mode'=>vp3_review_mode_v2($omitted)],[],[]);
$check('decision',$omittedTrace['tasks']['decision_status']==='contract_omitted'&&$omittedTrace['tasks']['contract_mode']==='omitted','Omitted contracts never receive review credit');
$current=['task:1101'=>['ref'=>'task:1101','kind'=>'task','revision'=>$goals[0]['sources']['task:1101']]];
$history=static fn($owner,$policy,$evidence,$rights)=>vp3_initiative_specialist_completed_work_v1($pdo,$owner,$policy,$evidence,$rights);
$latest=$history($one,$binding,$current,$access);
$check('results',($latest['tasks']['sources']??null)===['task:1101'],'Exact completion and receipt inform the next assessment');
for($i=0;$i<6;$i++){
    $old=['binding'=>$binding,'tool'=>'work.prepare_private','primary'=>'task:1101','sources'=>['task:1101'=>hash('sha256',"stale/$i")],
        'report'=>false,'focus'=>'Earlier revision'];
    if(!vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$old,hash('sha256',"old/$i"),$prior))throw new RuntimeException('Missing completed assignment');
    agent_worker_cloud_result_v1910($pdo,$one,scope_claim($one,$prior),true,'Earlier revision',['effect_state'=>'private_draft_ready','initiative_delivery'=>'pending']);
}
$check('results',$history($one,$binding,$current,$access)===$latest,'Six stale completions on the same primary cannot hide a current result');
for($i=0;$i<30;$i++){
    $busy=['binding'=>$binding,'tool'=>'work.prepare_private','primary'=>'task:1102',
        'sources'=>$goals[1]['sources'],'report'=>false,'focus'=>'Busy role'];
    if(!vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$busy,hash('sha256',"active/$i"),$active))throw new RuntimeException('Missing busy assignment');
}
$check('results',$history($one,$binding,$current,$access)===$latest,'Thirty newer active jobs cannot bury a verified result');
$assigned=static fn($page)=>array_values(array_filter(vp3_specialist_open_assignments_v1($pdo,1,17,$binding,$page),static fn($row)=>$row['role_id']==='tasks'));
$first=$assigned(0);$second=$assigned(1);
$check('results',count($first)===5&&(int)$first[0]['open_count']>=30,'Open assignment samples disclose overflow without expanding the prompt');
$check('results',array_slice($first,0,4)===array_slice($second,0,4)&&$first[4]['id']!==$second[4]['id'],'The overflow slot rotates without displacing the first four assignments');
$planRoles=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],$current,[],$epochs);
$check('results',vp3_review_inputs_v8($planRoles,$current,[])['tasks']['open_overflow']&&$planRoles['tasks']['latest_result']===$latest['tasks'],
    'OB1 receives both open work coverage and the current verified result');
$check('results',!$history($two,$binding,$current,$access),'Another owner cannot read the result');
$check('results',!$history($one,['agent_id'=>18]+$binding,$current,$access),'Another Agent cannot read the result');
$check('results',!$history($one,['conversation_id'=>171]+$binding,$current,$access),'Another conversation cannot read the result');
$check('results',!$history($one,['enabled'=>false]+$binding,$current,$access),'Matching revision alone cannot replace the full binding');
$check('results',!$history($one,$binding,['task:1101'=>['revision'=>str_repeat('a',64)]],$access),'A changed source revision removes the previous result');
$check('results',!$history($one,$binding,$current,['tasks'=>['allowed'=>false]]),'Revoked specialist access removes the previous result');
$pdo->exec("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=".$runs[0]);
$check('results',!$history($one,$binding,$current,$access),'A mismatched receipt cannot attest completed work');
if(count($groups)!==4||min($groups)<10)throw new RuntimeException('Incomplete planner coverage');
echo "OB1_PLANNER_V2=PASS mode=$mode roles=29 ".json_encode($groups)."\n";
