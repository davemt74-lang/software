<?php
declare(strict_types=1);

// Offline only. The fixture supplies isolated accounts, private storage, model transport and SQLite.
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require_once dirname(__DIR__).'/includes/agent-initiative-specialist-evidence-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-push-worker-v1.php';

require __DIR__.'/fixtures/agent-notification-text-v1.php';
$binding=vp3_initiative_policy_v1($one,17);
$feed=['agent_id'=>17,'conversation_id'=>170];
$caption=static function(array $context,array $target=[],int $mid=4501)use($feed,$one,$pdo){
    return vp3_main_push_caption_v1($pdo,$one,$target+$feed,
        ['id'=>$mid,'role'=>'assistant','user_id'=>null,'context_json'=>json_encode($context,JSON_THROW_ON_ERROR)],time());
};
scope_check($caption(['source'=>'agent_initiative'])===null,
    'An unverified Initiative marker cannot create a generic push.');

require_once dirname(__DIR__).'/includes/agent-review-decisions-v8.php';
require_once dirname(__DIR__).'/includes/agent-review-access-v8.php';
require_once dirname(__DIR__).'/includes/agent-owner-decisions-v6.php';
require_once dirname(__DIR__).'/includes/agent-coordination-rules-v1.php';
vp3_role_install_v3($pdo);
vp3_owner_install_v6($pdo);
$definitions=vp3_specialist_catalog_v1();
$ids=array_keys($definitions);
$rules=vp3_review_rules_v8($pdo,$one,17);
$migrated=vp3_review_rights_v8(vp3_specialist_cycle_access_v1($pdo,$one),$rules);
$newRecord=vp3_specialist_management_default_record_v1()+['revision'=>str_repeat('a',64),'persisted'=>false];
$defaults=vp3_specialist_management_project_v1($pdo,$one,vp3_specialist_management_rollout_v1($pdo),$newRecord);
$fresh=vp3_review_rights_v8(array_column($defaults['specialists'],null,'id'),$rules);
scope_check($migrated['gmail']['review']==='eligible'&&!$fresh['gmail']['enabled']
    &&$migrated===vp3_review_rights_v8(vp3_specialist_cycle_access_v1($pdo,$one),$rules),
    'Migrated Gmail access survives a read of the default profile.');
$eligible=array_filter($fresh,static fn($record)=>$record['review']==='eligible');
$shared=array_filter($eligible,static fn($record)=>array_intersect(['ask','report'],$record['routes']));
scope_check(count($fresh)===29&&count($eligible)===5&&count($shared)===3,'Fresh settings distinguish proactive permission from shared Chat triggers.');
$unknown=vp3_review_rights_v8([],null);
scope_check(!$unknown['tasks']['routes']&&$unknown['tasks']['review']==='unavailable'
    &&$unknown['tasks']['shared_rules']==='unavailable','Missing grants and settings confer no rights.');
if(!column_exists('users','role'))$pdo->exec('ALTER TABLE users ADD COLUMN role TEXT');
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
foreach($ids as $id)si_edit($id,['enabled'=>false]);
$denied=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],[],$ids);
scope_check(!array_intersect_key($denied,$definitions),'No disabled roles reach planning, even when all are due.');
foreach($ids as $id)si_edit($id,['enabled'=>true,'activity_mode'=>'on_request']);
$onRequest=vp3_review_rights_v8(vp3_specialist_cycle_access_v1($pdo,$one),$rules);
scope_check(count(array_keys(array_column($onRequest,'review'),'on_request_only'))===28,'All 28 request-only settings prevent background assignment.');
foreach($ids as $id)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
$proof=[];
foreach($ids as $id){
    $key='specialist:'.$id.':1';
    $proof[$key]=['specialist'=>$id,'ref'=>$key,'revision'=>hash('sha256',$key),'kind'=>'specialist_finding'];
}
$beforeEpochs=[];
$before=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],$proof,$ids,$beforeEpochs);
$decision=['depth'=>'compare','basis'=>'preference','preference'=>'applied','alternative'=>'wait',
    'next'=>'hold','source'=>null,'peer'=>null];
foreach($ids as $id)scope_check(isset($before[$id]),'Authorized '.$id.' has a review context.');
// A deterministic provider boundary exercises the contract. Never evaluate private instructions as executable code.
foreach([...$ids,'ob1'] as $id){
    $soul=$definitions[$id]['soul_role']??'main';
    $profile=agent_brain_soul_profile_v1($one,$soul);
    $marker='Private directive for '.$id.'. Hold the renewal only.';
    agent_brain_soul_update_v1($one,$soul,$profile['revision'],'save',$marker);
    $afterEpochs=[];
    $after=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],$proof,$ids,$afterEpochs);
    $refs=$id==='ob1'?array_keys($proof):$after[$id]['current_sources'];
    $inputs=vp3_review_inputs_v8($after,$proof,[]);
    $packet=['specialists'=>$after,'review_contract'=>vp3_review_contract_v8($inputs),'evidence'=>array_values($proof)];
    $simulate=static function(array $row,string $item)use($marker,$decision,$refs):array{
        $hold=$item==='renewal'&&str_contains($row['owner_soul_preferences']['text']??'',$marker);
        return array_replace($decision,['source'=>$refs[0],'next'=>$hold?'hold':'continue',
            'basis'=>$hold?'preference':'unchanged','preference'=>$hold?'applied':'unrelated']);
    };
    $changed=$simulate($after[$id],'renewal');
    $answer=json_encode(['jobs'=>[],'role_reviews'=>[$id=>array_values($changed)]],JSON_THROW_ON_ERROR);
    [$rest,$parsedReviews]=vp3_review_split_v8($answer,$packet);
    scope_check(count($inputs)===29&&array_keys(array_diff_assoc($afterEpochs,$beforeEpochs))===[$id]
        &&($before[$id]['ready_tools']??[])===($after[$id]['ready_tools']??[])
        &&$simulate($before[$id],'renewal')['next']==='continue'&&($parsedReviews[$id]['next']??null)==='hold'
        &&$simulate($after[$id],'other')===$simulate($before[$id],'other')&&$rest==='{"jobs":[]}',
        $id.' isolated revision, relevant decision, stable unrelated decision and tool set.');
    $before=$after;$beforeEpochs=$afterEpochs;
}
$taskRef='specialist:tasks:1';
$checked=array_replace($decision,['source'=>$taskRef,'basis'=>'conflict','next'=>'prepare','peer'=>'gmail']);
$proposals=['tasks'=>array_values($checked),'gmail'=>array_values($checked),'ob1'=>[...array_values($checked),'do not persist'],'unknown'=>array_values($checked)];
[, $parsedReviews]=vp3_review_split_v8(json_encode(['jobs'=>[],'role_reviews'=>$proposals],JSON_THROW_ON_ERROR),$packet);
scope_check(array_keys($parsedReviews)===['tasks']&&$parsedReviews['tasks']['next']==='verify'
    &&!vp3_review_job_allowed_v8(['tool'=>'tasks.read','primary'=>$taskRef],$parsedReviews)
    &&vp3_review_job_allowed_v8(['tool'=>'tasks.read','primary'=>'task:1002'],$parsedReviews),
    'A contradiction holds one primary. Foreign references, extra text and invented roles are rejected.');
scope_check(vp3_review_split_v8('{"jobs":[]}', $packet)===['{"jobs":[]}',[]],'Legacy plans never claim an instruction was applied.');
scope_check(vp3_role_profile_v3($two,'tasks')['version']===0,'Instructions do not cross owners.');

// Run all native inspection readers and the real planner, with an offline model boundary.
$seen=vp3_initiative_in_scope_v1($one,17,static function()use($pdo,$one,$binding){
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    vp3_specialist_cycle_tick_v1($pdo,$one,$binding,time()-601);
    $pdo->commit();
    $out=[];
    for($pass=0;$pass<5;++$pass){
        $claims=vp3_review_reserve_v2($pdo,$one,$binding);
        $out+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
    }
    return $out;
});
scope_check(count($seen)===28,'Native readers return 28 distinct inspection outcomes.');
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$supervisor=end($plans);
$runId=(int)$supervisor['id'];
$observed=0;$submitted=[];
$execute=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$runId),
    static function(string $prompt,string $protocol)use(&$observed,&$submitted,$decision){
        $submitted=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        if(db()->inTransaction()||$protocol!=='vp3.initiative-plan.v1')throw new LogicException('Unexpected call.');
        ++$observed;
        $rows=[];
        foreach($submitted['review_contract']['roles']??[] as $id=>$role){
            $rows[$id]=array_values(array_replace($decision,['basis'=>'unchanged','next'=>'continue','preference'=>'unrelated']));
        }
        return json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>'task:1002','refs'=>['task:1002'],
            'focus'=>'Prepare an outline of next steps for the open task.','report'=>true]],'role_reviews'=>$rows],JSON_THROW_ON_ERROR);
    });
$reviewed=$submitted['review_contract']['roles'];
$excluded=array_diff($ids,array_keys($reviewed));
scope_check($execute['ok']&&$observed===1&&count($submitted['specialists'])===29&&isset($reviewed['ob1'])
    &&!array_diff($excluded,array_keys($seen,'unavailable',true))&&!isset($reviewed['profile']),
    'One request carries all 29 contexts. Unavailable sources without evidence receive no review credit.');
$saved=$pdo->query("SELECT result_json FROM agent_workflow_actions WHERE run_id=$runId")->fetchColumn();
$receipt=json_decode($saved,true,32,JSON_THROW_ON_ERROR);
scope_check(array_keys($receipt['role_reviews_v8']??[])===array_keys($reviewed)&&!str_contains($saved,'Private directive')
    &&($receipt['role_reviews_v8']['ob1']['depth']??'')==='compare','Saved outcomes omit private text.');

$preps=scope_runs(1,17,'initiative.prepare');
$private=end($preps);
$privateId=(int)$private['id'];
$privateResult=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$privateId),
    static fn()=>'{"draft":"Here is a private outline for the open task."}');
$privateReceipt=json_decode($pdo->query("SELECT result_json FROM agent_workflow_actions WHERE run_id=$privateId")->fetchColumn(),true);
scope_check($privateResult['ok']&&$privateReceipt['initiative_delivery_reason']==='specialist_report'&&!scope_messages(),
    'Private specialist work cannot count as Chat engagement or authorize a notification.');
$job=reset($preps);
$jobId=(int)$job['id'];
$goal=json_decode($job['goal'],true,32,JSON_THROW_ON_ERROR);
$draft='I prepared the next steps for the open task. Review the date with its owner.';
$prepare=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$jobId),
    static fn()=>json_encode(['draft'=>$draft],JSON_THROW_ON_ERROR));
$post=$pdo->query("SELECT * FROM chat_messages WHERE role='assistant' AND conversation_id=170 ORDER BY id DESC LIMIT 1")->fetch();
$ctx=json_decode($post['context_json']??'{}',true,32,JSON_THROW_ON_ERROR);
scope_check($prepare['ok']&&($ctx['initiative_run_id']??0)===$jobId,'The approved job posted to its own private conversation.');
$mid=(int)$post['id'];
require_once dirname(__DIR__).'/includes/agent-initiative-response-v1.php';
$protocol=vp3_initiative_in_scope_v1($one,17,static function()use($pdo,$one,$binding){
    $timeline=vp3_response_checkpoint_v1($pdo,1,17,$binding,time());
    return vp3_agent_protocol_checkpoint_v1($pdo,$one,$binding,$timeline,time());
});
scope_check(count($protocol)===29&&!array_diff([...$ids,'ob1'],array_keys($protocol))
    &&($protocol['ob1']['phase']??'')==='reviewed','All specialist checkpoints and the verified OB1 assessment survive a missing full snapshot.');
foreach($seen as $role=>$coverage){
    scope_check(($protocol[$role]['coverage']??null)===$coverage&&!empty($protocol[$role]['attempt_epoch']),
        $role.' keeps its own inspection coverage, retry and timing evidence.');
}
scope_check(!str_contains(json_encode($protocol),$draft)&&!str_contains(json_encode($protocol),'authority'),
    'The fast path exports no private draft or authority.');
foreach([[1,17,171],[1,18,170],[2,17,170]] as [$wrongOwner,$wrongAgent,$wrongChat]){
    $blocked=false;
    try{vp3_agent_protocol_post_v1($pdo,$wrongOwner,$wrongAgent,$wrongChat,$mid,$ctx);}
    catch(RuntimeException $error){$blocked=$error->getCode()===503;}
    scope_check($blocked,'Foreign owner, agent or Chat cannot acknowledge a post.');
}
$pdo->beginTransaction();
try{
    $pdo->exec("UPDATE chat_messages SET context_json='{}' WHERE id=$mid");
    $rejected=false;
    try{vp3_agent_protocol_post_v1($pdo,1,17,170,$mid,$ctx);}
    catch(RuntimeException $error){$rejected=$error->getCode()===503;}
    scope_check($rejected,'An insert ID without its saved context cannot confirm a post.');
}finally{$pdo->rollBack();}
$draft=$post['message'];
$body=$caption($ctx,[],$mid);
$expected=vp3_specialist_catalog_v1()[vp3_initiative_goal_specialist_v1($goal)]['label']??null;
scope_check($expected!==null&&$body===$expected.' · A question about a finding needs your input.'&&!str_contains(json_encode($body),$draft),
    'A verified open receipt enables a privacy-safe push using its actual role label.');
scope_check(vp3_main_push_caption_v1($pdo,$one,$feed,$post,time(),true)===$expected.' · '.$draft,
    'Previews give the exact saved question without boilerplate, evidence IDs or repeated headings.');

scope_check(!$caption($ctx,['agent_id'=>18],$mid)&&!$caption($ctx,['conversation_id'=>180],$mid)
    &&!$caption($ctx,[],$mid+1)&&!$caption($ctx+['unexpected'=>true],[],$mid)
    &&!vp3_main_push_caption_v1($pdo,$two,$feed,$post,time()),
    'An edited, foreign or redirected message cannot send an alert.');
$replay=static function(int $id,string $body)use($pdo,$one):int{
    return vp3_initiative_in_scope_v1($one,17,static function()use($pdo,$one,$id,$body){
        $pdo->beginTransaction();
        try{
            vp3_initiative_owner_lock_v1($pdo,$one);
            $message=vp3_initiative_report_v1($pdo,$one,170,$body,[],$id);
            $pdo->commit();
            return $message;
        }catch(Throwable $error){$pdo->rollBack();throw $error;}
    });
};
scope_check($replay($jobId,$draft)===$mid&&count(scope_messages())===1,'Retry across the common delivery writer returns the same message.');
$rejected=false;
try{$replay($jobId,'Changed result');}catch(RuntimeException $error){$rejected=$error->getCode()===409;}
scope_check($rejected&&count(scope_messages())===1,'Mismatched replay fails without overwriting the historical result.');

$diag=vp3_review_diagnostics_v2($pdo,$one,$binding,time());
$visible=json_encode($diag,JSON_THROW_ON_ERROR);
scope_check(count($diag['authority'])===29&&count($diag['decisions'])===count($reviewed)
    &&$diag['decisions']['tasks']['outcome']==='queued'&&!isset($diag['decisions']['profile'])
    &&!str_contains($visible,'Private directive')&&!str_contains($visible,'fence')&&!str_contains($visible,'task:1002'),
    'DDD shows actual permissions and verified outcomes, never private instructions, references or server fences.');
$pdo->beginTransaction();
$pdo->exec("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=$runId");
$bad=vp3_review_diagnostics_v2($pdo,$one,$binding,time());
$pdo->exec("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=$jobId");
scope_check($bad['decisions']===[]&&!$caption($ctx,[],$mid),'Receipt mismatches invalidate the assessment and push independently.');
$pdo->rollBack();
$other=vp3_review_diagnostics_v2($pdo,$one,vp3_initiative_policy_v1($one,18),time());
scope_check(empty($other['decisions']),'A second agent cannot recover this assessment.');
// Exercise the worker admission filter, including the generic private-work adapter that owns a task primary.
$holdRun=scope_make_plan($one,18,'Test a held commitment');
$trial=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$holdRun),
    static function(string $prompt)use($decision):string{
        $data=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        if(!in_array('task:1003',$data['specialists']['tasks']['current_sources']??[],true))throw new LogicException('Missing task fixture.');
        $choice=array_values(array_replace($decision,['source'=>'task:1003']));
        return json_encode(['jobs'=>[
            ['tool'=>'work.prepare_private','primary'=>'task:1003','refs'=>['task:1003'],'focus'=>'Review the task privately.','report'=>false],
            ['tool'=>'work.prepare_private','primary'=>'calendar:event:1','refs'=>['calendar:event:1'],'focus'=>'Review the calendar privately.','report'=>false]
        ],'role_reviews'=>['tasks'=>$choice]],JSON_THROW_ON_ERROR);
    });
$held=json_decode($pdo->query("SELECT result_json FROM agent_workflow_actions WHERE run_id=$holdRun")->fetchColumn(),true);
$childRefs=[];
foreach(scope_runs(1,18,'initiative.prepare') as $child){
    $work=json_decode($child['goal'],true);
    if(($work['ob1_assessment_run_id']??0)===$holdRun)$childRefs[]=$work['primary'];
}
scope_check($trial['ok']&&($held['role_reviews_v8']['tasks']['next']??null)==='hold'
    &&$childRefs===['calendar:event:1'],'A held task is omitted while independent work is admitted in the same assessment.');
$changeRun=scope_make_plan($one,18,'New rule during review');
$attempts=0;
$race=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$changeRun),
    static function()use(&$attempts,$pdo,$one):string{
        $attempts++;
        $settings=vp3_coordination_rules_v1($pdo,$one,18);
        vp3_coordination_rule_settings_v1($pdo,$one,18,180,$settings['revision'],['tasks'=>['overdue'=>'watch']]);
        return '{"jobs":[]}';
    });
scope_check(!$race['ok']&&$attempts===1&&$changeRun!==$holdRun
    &&!(int)$pdo->query("SELECT COUNT(*) FROM vp3_role_journal_v3 WHERE kind='assessment' AND run_id=$changeRun")->fetchColumn(),
    'A routing change during inference invalidates that assessment before it can receive credit.');
// A separate, independently admitted obligation may reference exactly the same underlying source.
$promise=$goal;
$promise['focus']='Second independent promise on this source.';
vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$promise,hash('sha256','independent obligation'),$second);
$secondMessage=$replay($second,$draft);
scope_check($secondMessage!==$mid&&count(scope_messages())===2&&$replay($second,$draft)===$secondMessage,
    'Different saved runs with identical source, wording and destination retain separate message identities.');
vp3_coordination_rule_settings_v1($pdo,$one,17,170,$rules['revision'],['curiosity'=>['open_question'=>'watch']]);
scope_check(!$caption($ctx,[],$mid)&&!vp3_review_diagnostics_v2($pdo,$one,$binding,time())['decisions'],
    'Changing Ask to Watch cancels an unclaimed push and invalidates the old decision projection.');
si_edit('curiosity',['enabled'=>false]);
$denied=false;
try{vp3_initiative_followthrough_load_v1($pdo,$one,scope_principal($one,17),170,$mid);}
catch(Vp3SpecialistUnavailableV1 $error){$denied=$error->getCode()===403;}
scope_check($denied&&!$caption($ctx,[],$mid)&&count(scope_messages())===2,'Revocation blocks new actions without destroying history.');
si_edit('curiosity',['enabled'=>true]);
scope_check(!$caption($ctx,[],$mid),'Re-enabling a role does not restore an old authorization.');
// Main Feed identity must come from the authorized recipient each time, even with a name collision.
$pdo->exec("ALTER TABLE users ADD COLUMN password_hash TEXT DEFAULT 'fixture';
    CREATE TABLE agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY,conversation_id INTEGER UNIQUE);
    INSERT INTO agent_main_feeds_v1 VALUES (1,170),(2,190);
    UPDATE user_agents SET display_name='Rowan' WHERE id IN (17,18);
    UPDATE user_agents SET display_name='Mira' WHERE id=19");
$installation=static fn(int $owner,int $agent,int $chat)=>['owner_user_id'=>$owner,'agent_id'=>$agent,
    'conversation_id'=>$chat,'owner_hash'=>hash('sha256',$owner.':fixture')];
$a=$installation(1,17,170);$b=$installation(2,19,190);
[, $dest,$name]=vp3_main_push_identity_v1($pdo,$a);
$pdo->exec("UPDATE user_agents SET display_name='River' WHERE id=17");
[, $renamed,$newName]=vp3_main_push_identity_v1($pdo,$a);
[, $otherFeed,$otherName]=vp3_main_push_identity_v1($pdo,$b);
scope_check($name==='Rowan'&&$newName==='River'&&$otherName==='Mira'&&$dest===$renamed&&$otherFeed!==$dest,
    'A queued alert resolves the new display name while retaining its recipient and Chat.');
$pdo->exec("UPDATE user_agents SET display_name='River' WHERE id IN (18,19)");
foreach([$installation(1,18,180),$installation(1,19,190),$installation(2,17,170)] as $wrong){
    $blocked=false;
    try{vp3_main_push_identity_v1($pdo,$wrong);}catch(RuntimeException $e){$blocked=$e->getCode()===403;}
    scope_check($blocked,'A matching name grants no access to another agent or owner.');
}
$pdo->exec("UPDATE agent_main_feeds_v1 SET conversation_id=142 WHERE owner_user_id=1");
[, $defaultFeed,$defaultName]=vp3_main_push_identity_v1($pdo,$installation(1,0,142));
scope_check($defaultFeed['agent_id']===0&&$defaultName!==''&&$defaultName!=='River','The system agent uses its own fallback.');
vp3_specialist_events_install_v1($pdo);
$eventBinding=['agent'=>17,'chat'=>170,'revision'=>$binding['revision']];
vp3_specialist_event_record_v1($pdo,1,'gmail','test','test','fixture-notice',$eventBinding);
$stats=vp3_specialist_events_drain_v1($pdo,10);
$testPost=$pdo->query("SELECT m.* FROM chat_messages m JOIN vp3_specialist_events_v1 e ON e.message_id=m.id WHERE e.kind='test'")->fetch();
scope_check($testPost&&vp3_main_push_caption_v1($pdo,$one,$feed,$testPost,time())===null,
    'A delivered specialist test never enters the normal push route.');
$near=['specialists'=>['tasks'=>['owner_soul_preferences'=>['text'=>'preserve private instruction']]],
    'context'=>str_repeat('x',199800),'review_contract'=>vp3_review_contract_v8($inputs)];
$bounded=vp3_review_prompt_v8($near);
scope_check(strlen($bounded)<=200000&&!isset($near['review_contract'])&&str_contains($bounded,'preserve private instruction'),
    'Optional review metadata cannot displace a valid planning request at the byte limit.');
echo 'SPECIALIST_REMEDIATION_V8=PASS ('.$checks.' checks)'.PHP_EOL;
