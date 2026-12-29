<?php
declare(strict_types=1);

// No live services. Native private reports, grants, journal and planner.
// Only the seven dependency layouts below are controlled observations.
if(PHP_SAPI!=='cli'||function_exists('db')||!in_array($argv[1]??null,['--open','--closed'],true))exit(64);
$mode=substr($argv[1],2);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
foreach(['ob1-next-steps-v10','review-decisions-v8','initiative-specialist-reports-v1'] as $module)
    require_once dirname(__DIR__).'/includes/agent-'.$module.'.php';
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$roles=array_keys(vp3_specialist_catalog_v1());
if($mode==='open')$pdo->prepare("INSERT OR REPLACE INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
    ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
$presence=vp3_initiative_owner_context_v1($pdo,$one,$binding,false);
scope_check(!empty($presence['quiet_chat'])===($mode==='open'),"The planner sees Chat $mode");
trial_catalog_v7($pdo);
$claims=vp3_review_reserve_v2($pdo,$one,$binding,array_diff($roles,['commerce','advertising']));
$seen=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
scope_check(isset($seen['commerce'],$seen['advertising']),'Commerce and Advertising both checked the native store');
$authority=[];
$reports=vp3_initiative_specialist_reports_v1($pdo,$one,$binding,[],$authority);
$native=$authority['report_keys'];
$offer=$ad=null;
foreach($native as $key=>$row)if(($row['source_kind']??null)==='paid_exposure')$ad=$key;
foreach($native as $key=>$row)if(($row['source_kind']??null)==='offer_review'
    &&($row['offer_key']??null)===($native[$ad]['offer_key']??null))$offer=$key;
scope_check($ad!==null&&$offer!==null&&count($native)>8,'Independent native proof for the same offer spans more than one batch');
$waiting=vp3_role_stage_v3($pdo,$one,$binding,$authority,time());
$order=[...array_diff($waiting,[$offer,$ad]),$ad,$offer];
$batch=vp3_ob1_report_batch_v9($order,$native);
scope_check(count($batch)===8&&array_slice($batch,0,2)===array_slice($order,0,2)&&in_array($offer,$batch,true)
    &&in_array($ad,$batch,true),'A partner joins the eight-slot reservation behind both protected reports');
$catalog=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],[],$roles,$epochs);
$make=static function(array $items,array $reports,array $catalog):array{
    foreach($items as $ref=>$row)$catalog[$row['specialist']]['current_sources'][]=$ref;
    $contract=vp3_review_contract_v8(vp3_review_inputs_v8($catalog,$items,$reports));
    return ['specialists'=>$catalog,'specialist_reports'=>$reports,'evidence'=>array_values($items),
        'assignment_menu'=>[['primary'=>array_keys($items),'tools'=>['work.prepare_private'=>[false]]]],
        'budget'=>['max_jobs'=>3],'review_contract'=>$contract];
};
$select=static function(array $keys,array $auth,array $permissions)use($pdo,$one,$binding,$reports,$make,$catalog):array{
    $selected=[];
    $read=vp3_role_plan_reports_v3($pdo,$one,$binding,$permissions,$reports,$auth,null,$selected,$keys);
    $packet=$make([],$read,$catalog);
    $steps=vp3_ob1_next_steps_v10($packet,[],time());
    return [$selected,$auth['comparison_context']??[],$packet,$steps];
};
[$together,,$packet,$steps]=$select($batch,$authority,$epochs);
$pair=$steps['compare'][0]??[];
scope_check(count($together)===8&&($pair['check']??null)==='related'&&$pair['reviewer']==='advertising'
    &&$pair['peer']==='commerce','The planner offers the native independent comparison');
$first=[$ad];
[$chosen,$prior,,$alone]=$select($first,$authority,$epochs);
scope_check(array_keys($chosen)===$first&&!$prior&&!isset($alone['compare']),'No other unacknowledged reservation can enter the assessment');
vp3_role_accept_v3($pdo,$scope,array_values($chosen),'ob1',time(),3201);
[$selected,$context,$packet,$steps]=$select([$offer],$authority,$epochs);
scope_check(array_keys($selected)===[$offer]&&$context===$chosen&&($steps['compare'][0]['check']??null)==='related'
    &&end($packet['specialist_reports'])===$native[$ad],
    'An acknowledged native observation joins a later batch strictly as context');
vp3_role_check_reports_v3($pdo,$one,$binding,$selected,true,$context);
$pair=$steps['compare'][0];
[, $verified]=vp3_review_split_v8(json_encode(['jobs'=>[],'role_reviews'=>[
    $pair['reviewer']=>['compare','new_fact','default','wait','review',$pair['source'],$pair['peer']],
    $pair['peer']=>['routine','new_fact','default','wait','review',$pair['peer_source'],null]]]),$packet);
scope_check(($verified[$pair['reviewer']]['comparison']['outcome']??null)==='qualified',
    'The two-source validator independently confirms the native offer comparison');
$other=$epochs;
$other['advertising']=hash('sha256','changed access');
scope_check(!$select([$offer],$authority,$other)[1],'A different role grant cannot reuse a prior report');
$stale=$authority;
$stale['report_keys'][$ad]['source_revision']=hash('sha256','changed source');
scope_check(!$select([$offer],$stale,$epochs)[1],'A digest does not authorize a changed native report');
$stale=$authority;
$stale['coverage']['advertising']='unavailable';
scope_check(!$select([$offer],$stale,$epochs)[1],'An unavailable source cannot serve prior context');
$pdo->exec("SAVEPOINT simulate_change; UPDATE vp3_ad_wallets SET balance=0");
try{
    vp3_role_check_reports_v3($pdo,$one,$binding,$selected,true,$context);
    throw new LogicException('Missing native authorization was accepted');
}catch(Vp3InitiativeSourcesChangedV1){
    scope_check(true,'A changed native source fails revalidation before saving');
}
$pdo->exec("UPDATE vp3_role_journal_v3 SET expiry_epoch=1 WHERE kind='report' AND ob1_epoch>0");
scope_check(!$select([$offer],$authority,$epochs)[1],'Expired context is never rehydrated from the journal');

$pdo->exec("ROLLBACK TO simulate_change; RELEASE simulate_change");
$goal=['binding'=>$binding,'sources'=>[],'canonical_sources'=>[],'ob1_brief_v9'=>true,'ob1_reports_v9'=>[$offer]];
scope_check(vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$goal,hash('sha256','verified-later-batch'),$run),
    'A later assessment reserves the new report alone');
$offered=null;
$executed=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),static function(string $prompt)use(&$offered):string{
    $offered=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);
    return '{"jobs":[]}';
},allowDelivery:false);
scope_check(!empty($executed['ok'])&&!$offered['tools']&&!$offered['budget']['max_jobs']
    &&($offered['review_contract']['next_steps']['compare'][0]['check']??null)==='related'
    &&count($offered['comparison_context_only']??[])===1,
    'A zero-job assessment gets both native observations for one authorized comparison');
$receipts=$pdo->query("SELECT evidence,run_id FROM vp3_role_journal_v3 WHERE kind='report' AND ob1_epoch>0")
    ->fetchAll(PDO::FETCH_KEY_PAIR);
scope_check((int)$receipts[$ad]===3201&&(int)$receipts[$offer]===$run&&count($receipts)===2,
    'The new receipt advances once and the prior receipt keeps its original acknowledgment');

// Put the relevant observation behind other records and fill all comparison
// slots. The number of offers is bounded, verification is independent of it.
$dependencies=[
    ['planning','location',['occurrence_id'=>2,'setup_margin_minutes'=>5],
        ['occurrence_id'=>2,'delay_minutes'=>15,'uses_live_fix'=>true,'accuracy'=>'within_saved_zone','consent_active'=>true,'delayed_fix'=>false],'setup_margin'],
    ['transcripts','gmail',['event_ref'=>'visit','event_date'=>'2028-02-20','conditional'=>true,'room'=>'A'],
        ['event_ref'=>'visit','event_date'=>'2028-02-20','latest_turn'=>true,'room'=>'B'],'venue_conflict'],
    ['coding','github',['repository'=>'example','pull_request'=>1,'tested_revision'=>'old','reproduced'=>true],
        ['repository'=>'example','pull_request'=>1,'head'=>'new','source_kind'=>'watched_pull_request'],'different_build'],
    ['production','operator',['request_ref'=>'shoot','capture_state'=>'unassigned'],
        ['request_ref'=>'shoot','callback_verified'=>true,'replacement_offered'=>true],'replacement_choice'],
    ['commerce','canvas',['order_ref'=>'order','order_revision'=>2],
        ['order_ref'=>'order','order_revision'=>2,'resolution_verified'=>true],'verify_resolution'],
    ['annotation','research',['document_ref'=>'book','document_revision'=>5,'range_ref'=>'p2'],
        ['document_ref'=>'book','document_revision'=>5,'range_ref'=>'p2','original_verified'=>true],'original_passage'],
    ['hardware','video',['device_ref'=>'board','device_revision'=>2,'simulated'=>true],
        ['device_ref'=>'board','device_revision'=>3,'physical'=>true],'separate_revisions']
];
$record=static fn($role,$ref)=>['specialist'=>$role,'ref'=>$ref,'revision'=>hash('sha256',$ref)];
$shortlist=[];
foreach(['a','b','c'] as $key){
    $shortlist[$key]=['site_kind'=>'vinyl_blocked','case_ref'=>hash('sha256','common'),
        'priority'=>'high','status'=>'open','kind'=>'specialist_finding']+$record('connected-sites',$key);
}
$now=time();
$shortlist['routine']=['deadline_epoch'=>$now+7200]+$record('tasks','routine');
$choice=$make($shortlist,[],$catalog);
$choice['specialists']['connected-sites']['assigned']=[['sources'=>['a']]];
$choice['budget']['max_jobs']=1;
$steps=vp3_ob1_next_steps_v10($choice,$shortlist,$now);
scope_check(($steps['consider_by_source_role']['connected-sites']??'')==='b',
    'A second site with the same case type stays actionable ahead of a distant routine deadline');
$shortlist['routine']['deadline_epoch']=$now+300;
$steps=vp3_ob1_next_steps_v10($choice,$shortlist,$now);
scope_check(($steps['consider_by_source_role']['tasks']??'')==='routine','An imminent deadline still wins');
$choice['budget']['max_jobs']=3;
$steps=vp3_ob1_next_steps_v10($choice,$shortlist,$now);
scope_check(($steps['additional_obligations']??[])===['c'],'An independent urgent case can use spare capacity exactly once');
foreach($dependencies as [$role,$peer,$a,$b,$effect]){
    $items=[];
    foreach(range(1,5) as $i)$items["independent:$i"]=$record($role,"independent:$i");
    $items['left']=$a+$record($role,'left');
    $items['right']=$b+$record($peer,'right');
    $items['projection']=['canonical_source_revision'=>$items['left']['revision']]+$record('tasks','projection');
    $sample=$make($items,[],$catalog);
    $picks=vp3_ob1_next_steps_v10($sample,$items,time(),$vetoes);
    scope_check(($picks['compare'][0]['check']??null)===$effect,"$effect found beyond the first three observations");
    $sample['review_contract']['optional_comparisons']['pairs']=[
        ['from'=>'education','to'=>'profile'],['from'=>'marketing','to'=>'curiosity']];
    foreach([false,true] as $reverse){
        if($reverse)$sample['evidence']=array_reverse($sample['evidence']);
        $picks=vp3_ob1_next_steps_v10($sample,$items,time(),$vetoes);
        $guarded=$effect!=='original_passage';
        $blocked=array_column($vetoes,'source');
        sort($blocked);
        scope_check(empty($picks['compare'])&&$blocked===($guarded?['left','projection','right']:[])
            &&!array_intersect($blocked,$picks['consider_by_source_role']??[])
            &&vp3_review_job_allowed_v8(['primary'=>'independent:1','refs'=>['independent:1']],$vetoes)
            &&vp3_review_job_allowed_v8(['primary'=>'independent:1','refs'=>['independent:1','right']],$vetoes)===!$guarded,
            "$effect respects permission, independent work and supporting evidence with both slots full");
    }
    $sample['specialists'][$peer]['review_access']['review']='denied';
    vp3_ob1_next_steps_v10($sample,$items,time(),$vetoes);
    scope_check(!$vetoes,"$effect does not rely on withdrawn peer access");
}

$input=$make($items,[],$catalog);
$input['tools']=vp3_initiative_tools_catalog_v1($pdo,$one,$binding,[]);
$input['specialists']['tasks']['owner_soul_preferences']=['version'=>2,'text'=>'Keep the owner’s exact wording.'];
$input['specialists']['tasks']['cooperation']='Distinct coordination rule.';
$copy=$input;
$before=strlen(vp3_role_prompt_v3($input));
$raw=vp3_review_prompt_v8($input);
$after=strlen($raw);
$wire=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
scope_check($after+5000<$before&&$input===$copy&&count($wire['specialists'])===29
    &&$wire['review_contract']===$copy['review_contract']&&$wire['specialists']['tasks']===$copy['specialists']['tasks']
    &&$wire['evidence']===$copy['evidence'],'Compact instructions keep all 29 roles, owner overrides and current evidence');
foreach($wire['shared_specialist_instructions'] as $rule)foreach($rule['applies_to'] as $id){
    $wire['specialists'][$id]['cooperation']=$rule['cooperation'];
    $wire['specialists'][$id]['operating_outline']['budget']['model_budget']=$rule['model_budget'];
}
scope_check($wire['specialists']==$copy['specialists'],'Every role instruction survives a lossless round trip');
scope_check(!empty($wire['shared_tool_terms']),'Repeated execution conditions are shared in the transmitted packet');
foreach($wire['tools'] as $id=>$tool){
    $terms=$tool['tool_contract']['shared_terms']??null;
    if($terms===null)continue;
    $contract=$tool['tool_contract'];
    unset($contract['shared_terms']);
    $contract+=$wire['shared_tool_terms'][$terms];
    if(isset($copy['tools'][$id]['tool_contract']['description']))$contract+=['description'=>$tool['description']];
    $wire['tools'][$id]['tool_contract']=$contract;
}
scope_check($wire['tools']==$copy['tools'],'Every permission, readiness flag, cost and verification requirement survives reconstruction');
scope_check(!scope_messages(),'No live messages or alerts are sent');
echo "OB1_REVIEW_V11=PASS mode=$mode checks=$checks roles=29 before=$before after=$after\n";
