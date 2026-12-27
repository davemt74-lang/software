<?php
declare(strict_types=1);

// SQLite, normal owner policy, native planner and receipts. A controlled model
// exercises two invalid replies without making any external request.
if(PHP_SAPI!=='cli'||!in_array($argv[1]??null,['--open','--closed'],true))exit(64);
$mode=substr($argv[1],2);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
foreach(['review-decisions-v8','owner-decisions-v6','ob1-next-steps-v10','initiative-specialist-evidence-v1'] as $file)
    require_once dirname(__DIR__).'/includes/agent-'.$file.'.php';
vp3_role_install_v3($pdo);
vp3_owner_install_v6($pdo);
$pdo->exec("ALTER TABLE users ADD COLUMN role TEXT; UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
if($mode==='closed')$pdo->exec('DELETE FROM agent_activity_state');
vp3_agent_memory_scope_set_current_v410(1,17);
$binding=vp3_initiative_policy_v1($one,17);
$ids=array_keys(vp3_specialist_catalog_v1());
foreach($ids as $role)si_edit($role,['enabled'=>true,'activity_mode'=>'proactive']);
$now=time();
foreach([1101,1102] as $id)$taskInsert->execute([$id,1,17,"Review record $id","next-$id",
    json_encode(['task_status'=>'open','due_at'=>gmdate('Y-m-d H:i:s',$now-60)])]);
$run=scope_make_plan($one,17,'Review independent private tasks');
$job=static fn($ref)=>['primary'=>$ref,'refs'=>[$ref],'focus'=>'Check private record','tool'=>'work.prepare_private','report'=>false];
$requests=[];
$model=static function($json)use(&$requests,$job):string{
    $requests[]=json_decode($json,true,32,JSON_THROW_ON_ERROR);
    return json_encode(['jobs'=>[$job('task:1002'),array_replace($job('task:1002'),['report'=>true]),$job('task:1101')]]);
};
$done=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),$model,allowDelivery:false);
scope_check($done['ok']&&count($requests)===2&&isset($requests[1]['source_repair']),'A retry with one ambiguous group still admits independent work');
scope_check(isset($requests[0]['review_contract']['next_steps']['consider_by_source_role']['tasks']),'Planner receives a role-specific independent candidate');
$children=array_filter(array_map(static fn($r)=>json_decode($r['goal'],true),scope_runs(1,17,'initiative.prepare')),
    static fn($g)=>($g['ob1_assessment_run_id']??null)===$run);
scope_check(array_column($children,'primary')===['task:1101']&&!reset($children)['report'],'Neither competing consent flag is selected');
$run=scope_make_plan($one,17,'Assess the remaining independent work');
$done=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),static function($raw)use($job):string{
    $packet=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    $ref=$packet['review_contract']['next_steps']['consider_by_source_role']['tasks']??null;
    scope_check(in_array($ref,['task:1002','task:1102'],true),'An assigned item leaves another task in the same role available');
    return json_encode(['jobs'=>[array_replace($job('task:1101'),['refs'=>['task:1101','task:1002']]),$job('task:1102')],
        'role_reviews'=>['tasks'=>['verify','missing','default','verify','verify','task:1002',null]]]);
},allowDelivery:false);
$children=array_filter(array_map(static fn($r)=>json_decode($r['goal'],true),scope_runs(1,17,'initiative.prepare')),
    static fn($g)=>($g['ob1_assessment_run_id']??null)===$run);
scope_check($done['ok']&&array_column($children,'primary')===['task:1102'],'A held supporting source blocks only work that depends on it');
$trace=vp3_review_trace_v2(['tasks'=>[]],['planning'=>['next'=>'verify','source'=>'calendar:event:1']],
    ['ob1'=>['next'=>'hold','source'=>'calendar:event:1']],['repair_attempted'=>true],
    [array_replace($job('task:1101'),['refs'=>['task:1101','calendar:event:1']])],[]);
scope_check($trace['tasks']['subject_outcomes']===[['subject'=>1,'state'=>'hold']]
    &&!str_contains(json_encode($trace),'calendar:'),'A held dependency wins over verification and its private reference stays out of the trace');
scope_check(!scope_messages(),'Private planning never posts to Chat');
$roles=[...$ids,'ob1'];
$items=[];
foreach($roles as $role)foreach(['present','free','later'] as $kind){
    $key="review:$role:$kind";
    $items[$key]=['ref'=>$key,'specialist'=>$role,'revision'=>hash('sha256',$key),'deadline_epoch'=>$now+($kind==='later'?600:120)];
}
$epochs=[];
$catalog=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],$items,$ids,$epochs);
foreach($roles as $role)$catalog[$role]['assigned']=[['sources'=>["review:$role:present"],'state'=>'retry_scheduled']];
$packet=['specialists'=>$catalog,'evidence'=>array_values($items),'budget'=>['max_jobs'=>1],
    'review_contract'=>vp3_review_contract_v8(vp3_review_inputs_v8($catalog,$items,[]))];
scope_check(count($packet['review_contract']['roles'])===29,'The scoped planner can review all 28 specialists and OB1');
foreach($roles as $role){
    $sample=$packet;
    $sample['assignment_menu']=[['primary'=>array_map(fn($kind)=>"review:$role:$kind",['present','later','free']),
        'tools'=>['work.prepare_private'=>[false]]]];
    $pick=vp3_ob1_next_steps_v10($sample,$items,$now);
    scope_check(($pick['consider_by_source_role']??[])===[$role=>"review:$role:free"],"$role considers the first unoccupied deadline");
    $sample['specialists'][$role]['review_access']['review']='on_request_only';
    scope_check(!vp3_ob1_next_steps_v10($sample,$items,$now),"$role loses suggestions when access is withdrawn");
}
$left='review:transcripts:free';$right='review:gmail:free';
$items[$left]+=['event_ref'=>'shared','event_date'=>'2031-07-31','conditional'=>true,'room'=>'PRIVATE A'];
$items[$right]+=['event_ref'=>'shared','event_date'=>'2031-07-31','latest_turn'=>true,'room'=>'PRIVATE B'];
$compare=vp3_ob1_next_steps_v10($packet,$items,$now);
scope_check(($compare['compare'][0]['check']??null)==='venue_conflict'&&!str_contains(json_encode($compare),'PRIVATE'),
    'Current independent disagreement comes first without copying message text');
$conflictPacket=$packet;
$conflictPacket['assignment_menu']=[['primary'=>[$left,$right,'review:transcripts:later'],'tools'=>['work.prepare_private'=>[false]]]];
scope_check(vp3_ob1_next_steps_v10($conflictPacket,$items,$now)['consider_by_source_role']===['transcripts'=>'review:transcripts:later'],
    'A peer conflict leaves the unrelated transcript available for consideration');
$conflictPacket['budget']['max_jobs']=0;
scope_check(vp3_ob1_next_steps_v10($conflictPacket,$items,$now)===[],'An inspection-only assessment cannot receive assignment suggestions');
$packet['review_contract']['next_steps']=$compare;
$packet['evidence']=array_values($items);
[, $validated]=vp3_review_split_v8(json_encode(['jobs'=>[],'role_reviews'=>[
    'transcripts'=>['compare','obligation','default','prepare','prepare',$left,'gmail'],
    'gmail'=>['routine','new_fact','default','prepare','prepare',$right,null]]]),$packet,$now,$now);
scope_check($validated['transcripts']['comparison']['outcome']==='dissent'&&$validated['transcripts']['next']==='verify',
    'The independent two-source validator confirms the conflict and requires verification');
$items[$right]['canonical_source_revision']=$items[$left]['revision'];
scope_check(empty(vp3_ob1_next_steps_v10($packet,$items,$now)['compare']),'Two projections of the same original cannot create peer evidence');
$packet['review_contract']['next_steps']['padding']=str_repeat('x',200001);
vp3_review_prompt_v8($packet);
scope_check(!isset($packet['review_contract']['next_steps'])&&isset($packet['review_contract']['criteria']),'Optional hints yield to the full original review contract');
$native=['first'=>['specialist'=>'tasks'],'second'=>['specialist'=>'planning'],
    'large'=>['specialist'=>'github','body'=>str_repeat('x',24000)],'last'=>['specialist'=>'mission']];
scope_check(vp3_ob1_report_batch_v9(array_keys($native),$native)===['first','second','last'],'One oversized item does not stall later independent reports');
scope_check(vp3_ob1_report_batch_v9(['large','last'],$native)===['large','last'],'The same item retains its guaranteed oldest slot next time');
echo "OB1_NEXT_STEPS_V10=PASS mode=$mode roles=".count($roles)." checks=$checks\n";
