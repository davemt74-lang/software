<?php
declare(strict_types=1);

require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/agent-specialist-initiative-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-specialist-evidence-v1.php';
$binding=vp3_initiative_policy_v1($one,17);
function phase3_soul(array $user,string $role,string $text):void{
    $profile=agent_brain_soul_profile_v1($user,$role);
    agent_brain_soul_update_v1($user,$role,$profile['revision'],'save',$text);
}
$end='Wait for owner confirmation before changing the delivery date.';
$long=str_repeat('猫',23999-mb_strlen($end)).$end;
phase3_soul($one,'tasks',$long);
$catalog=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],[]);
scope_check(str_contains($catalog['tasks']['owner_soul_preferences']['text']??'',$end),'the end of a nearly 24,000-character owner instruction reaches the planner');
$sql=vp3_specialist_task_sql_id_v1($pdo);
$stmt=$pdo->prepare("SELECT $sql AS specialist FROM (SELECT ? goal,'initiative.prepare' capability_key) r");
foreach([
    ['tool'=>'connected-sites.scan','connected_site_target'=>['provider'=>'stoneward']],
    ['tool'=>'reminders.read','office_entry'=>true],['tool'=>'reminders.read','office_entry'=>false],
    ['tool'=>'canvas.prepare','opportunity_lane'=>'app_suggestions'],['tool'=>'tasks.read']
] as $case){
    $stmt->execute([json_encode($case,JSON_THROW_ON_ERROR)]);
    scope_check($stmt->fetchColumn()===vp3_initiative_goal_specialist_v1($case),'native ownership agrees with task history for '.$case['tool']);
}
$items=[];foreach([1,2,3] as $n)$items["specialist:research:$n"]=['specialist'=>'research','revision'=>hash('sha256',(string)$n)];
$first=vp3_role_page_v3($items,[],2);
$next=vp3_role_page_v3($items,['research'=>hash('sha256',array_key_last($first))],2);
scope_check(count($first)===2&&array_key_first($next)==='specialist:research:3','two places leave a continuation to the third finding');
$definitions=vp3_specialist_catalog_v1();
scope_check(count($definitions)===28&&count(array_filter(array_column($definitions,'default_enabled')))===5
    &&count(array_keys(array_column($definitions,'default_activity_mode'),'on_request'))===5
    &&$definitions['gmail']['soul_role']==='email'&&$definitions['app-suggestions']['slot_group']==='coding',
    'catalog retains the 28 distinct IDs, Gmail alias, shared slot, five defaults and five request-only defaults');
scope_check(!vp3_role_ready_v3($pdo),'upgrade is additive and no read installs storage');
vp3_role_install_v3($pdo);vp3_role_install_v3($pdo);
if(!column_exists('users','role'))$pdo->exec('ALTER TABLE users ADD COLUMN role TEXT');
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
foreach($definitions as $id=>$info){
    si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
    $soul=vp3_role_profile_v3($one,$id);
    $outline=vp3_specialist_operating_outline_v1($id);
    scope_check(!empty($outline['objective'])&&!empty($outline['sequence'])&&$soul['role']===$info['soul_role']
        &&strlen($soul['revision'])===64&&strlen($soul['content'])>20,$id.' resolves an individual Soul and operating sequence');
}
$access=vp3_specialist_cycle_access_v1($pdo,$one);
scope_check(count(array_filter($access,static fn($r)=>$r['allowed']))===28,'all 28 authorized proactive roles share the same worker contract');
phase3_soul($one,'main','Check the real receipt before announcing a result.');
$epochs=[];
$catalog=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],[],array_keys($definitions),$epochs);
scope_check(count($epochs)===29&&count(array_unique($epochs))===29&&isset($catalog['ob1']['owner_soul_preferences'])
    &&!$catalog['tasks']['owner_soul_preferences']['shortened'],'28 roles and OB1 carry independent revisions and full text');
scope_check(str_contains(vp3_role_prompt_v3(['specialists'=>$catalog]),$end),'UTF-8 instruction survives the serialized 29-role planning packet');
$tooLarge=false;
try{vp3_role_prompt_v3(['specialists'=>array_fill(0,4,$catalog['tasks'])]);}catch(Vp3RoleContextLimitV3 $e){$tooLarge=true;}
scope_check($tooLarge,'an oversized aggregate is rejected before inference without truncating individual instructions');
$another=vp3_initiative_policy_v1($one,18);$otherOwner=vp3_initiative_policy_v1($two,19);
$scope=vp3_role_scope_v3($one,$binding);
scope_check(vp3_role_profile_v3($two,'tasks')['version']===0&&vp3_initiative_specialist_plan_context_v1($pdo,$one,$another,[],[])['tasks']['owner_soul_preferences']===$catalog['tasks']['owner_soul_preferences'],
    'a second Agent shares account edits, a second owner does not');
$stale=['binding'=>$binding,'sources'=>['task:1002'=>str_repeat('a',64)],'tool'=>'tasks.read','primary'=>'task:1002','report'=>false];
$stale['_role_guard_v3']=['role'=>'ob1','digest'=>str_repeat('f',64)];
vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$stale,hash('sha256','version guard'),$staleRun);
$stored=$pdo->query("SELECT goal FROM agent_workflow_runs WHERE id=$staleRun")->fetchColumn();
scope_check(json_decode($stored,true)['_role_guard_v3']['role']==='tasks'&&!str_contains($stored,$end),'enqueue replaces forged attribution and stores no Soul text');
phase3_soul($one,'tasks','New instructions veto the earlier task.');
$calls=0;
$stopped=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$staleRun),static function()use(&$calls){++$calls;return '{}';});
scope_check(!$stopped['ok']&&!$calls,'a changed role revision stops the queued worker before inference');
phase3_soul($one,'tasks',$long);
vp3_agent_memory_scope_set_current_v410(1,17);
$pdo->beginTransaction();vp3_initiative_owner_lock_v1($pdo,$one);
vp3_specialist_cycle_tick_v1($pdo,$one,$binding,time()-601);$pdo->commit();
$claims=vp3_review_reserve_v2($pdo,$one,$binding);$role=array_key_first($claims);
scope_check(count($claims)>1,'real worker claims more than one independent role');
$results=[];
foreach($claims as $id=>$claim)$results[$id]=vp3_review_result_v2($id,['coverage'=>[$id=>'ready'],'items'=>[]]);
phase3_soul($one,$definitions[$role]['soul_role'],'A newer owner correction takes effect immediately.');
$accepted=vp3_review_commit_v2($pdo,$one,$binding,$claims,$results);
scope_check(!isset($accepted[$role])&&count($accepted)===count($claims)-1,'a mid-inspection edit rejects only that role');
if($role==='tasks')phase3_soul($one,'tasks',$long);
$seen=$accepted;
for($pass=0;$pass<7&&count($seen)<28;++$pass){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);$results=[];
    foreach($claims as $id=>$claim)$results[$id]=vp3_review_result_v2($id,['coverage'=>[$id=>'queue_only'],'items'=>[]]);
    $seen+=vp3_review_commit_v2($pdo,$one,$binding,$claims,$results);
    if(count($seen)===27&&!isset($seen[$role]))sleep(1);
}
scope_check(count($seen)===28&&count(vp3_role_rows_v3($pdo,$scope,'inspection',time()))===28,
    'all 28 roles persist a verified or explicitly queue-only observation under the same Agent');
$epochs=[];
vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],[],[], $epochs);
$native=[];
foreach(['research','gmail','tasks'] as $id)$native[hash('sha256',$id)]=['specialist'=>$id==='gmail'?'email':$id,'summary'=>'PRIVATE DO NOT SAVE'];
$now=time();$coverage=['research'=>'complete','gmail'=>'complete','tasks'=>'complete'];
$authority=['coverage'=>$coverage,'report_keys'=>$native];
vp3_role_stage_v3($pdo,$one,$binding,$authority,$now);
$batch=vp3_role_select_v3($pdo,$one,$binding,$native,$epochs,'ob1');
scope_check(count($batch)===2&&vp3_role_select_v3($pdo,$one,$binding,$native,$epochs,'mind')===[],
    'Top of Mind projects three reports independently while OB1 has two places');
$pdo->beginTransaction();vp3_role_accept_v3($pdo,$scope,array_values($batch),'ob1',$now,321);$pdo->rollBack();
scope_check(vp3_role_select_v3($pdo,$one,$binding,$native,$epochs,'ob1')===$batch,'a failed assessment does not consume a report');
vp3_role_accept_v3($pdo,$scope,array_values($batch),'ob1',$now,322);
vp3_owner_reviewed_v6($pdo,$one,$binding,$batch,$native,322,$now);
vp3_owner_reviewed_v6($pdo,$one,$binding,$batch,$native,322,$now);
$ownerReceipts=$pdo->query("SELECT * FROM vp3_owner_decisions_v6 WHERE kind='report'")->fetchAll(PDO::FETCH_ASSOC);
scope_check(count($ownerReceipts)===2&&!str_contains(json_encode($ownerReceipts),'PRIVATE')
    &&!array_filter($ownerReceipts,static fn($r)=>$r['message_id']||$r['outcome']!=='unknown'),
    'only reviewed handoffs appear once, with no source text or inferred owner response');
$third=vp3_role_select_v3($pdo,$one,$binding,$native,$epochs,'ob1');
scope_check(array_keys($third)===[hash('sha256','tasks')],'the third report remains eligible after the first batch');
$authority['report_keys']=array_slice($native,0,1,true);
$authority['coverage']['tasks']='unavailable';
vp3_role_stage_v3($pdo,$one,$binding,$authority,$now+1);
$progress=vp3_role_progress_v3($pdo,$one,$binding,$access,$now+1);
scope_check($progress['tasks']['report_status']==='unavailable'&&$progress['tasks']['last_projection_epoch']===$now
    &&($progress['gmail']['waiting_reports']??0)===0,'one unavailable source retains its last projection while a confirmed withdrawal removes another');
$authority['report_keys']=$native;$authority['coverage']=$coverage;
vp3_role_stage_v3($pdo,$one,$binding,$authority,$now+2);
scope_check(vp3_role_select_v3($pdo,$one,$binding,$native,$epochs,'ob1')===$third,'the exact unconsumed report returns on recovery without reviving the withdrawn revision');
vp3_role_accept_v3($pdo,$scope,array_values($third),'ob1',$now+2,323);
scope_check(!vp3_role_select_v3($pdo,$one,$binding,$native,$epochs,'ob1')
    &&!vp3_role_rows_v3($pdo,vp3_role_scope_v3($one,$another),'report',$now)
    &&!vp3_role_rows_v3($pdo,vp3_role_scope_v3($two,$otherOwner),'report',$now),'all current items converge while another Agent and owner see none');
$real=[];
foreach($first as $ref=>$item)$real[$ref]=$item+['ref'=>$ref,'kind'=>'specialist_finding'];
vp3_role_assessed_v3($pdo,$one,$binding,324,$epochs,[],$real,[],['specialist_research']);
scope_check(array_key_first(vp3_role_page_v3($items,vp3_role_positions_v3($pdo,$one,$binding),2))==='specialist:research:3'
    &&!vp3_role_positions_v3($pdo,$one,$another),'a committed position survives reload under its original scope only');
$raw=json_encode($pdo->query('SELECT * FROM vp3_role_journal_v3')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);
scope_check(!str_contains($raw,$end)&&!str_contains($raw,'PRIVATE DO NOT SAVE')&&!str_contains($raw,'specialist:research:'),
    'journal retains only scoped hashes and state with no report body, private reference or instruction text');
// A second Agent runs the real registered source readers on the same owner's isolated fixture data.
$nativeCoverage=vp3_initiative_in_scope_v1($one,18,static function()use($pdo,$one,$another){
    $pdo->beginTransaction();vp3_initiative_owner_lock_v1($pdo,$one);
    vp3_specialist_cycle_tick_v1($pdo,$one,$another,time()-601);$pdo->commit();
    $seen=[];
    for($pass=0;$pass<5;++$pass){
        $claims=vp3_review_reserve_v2($pdo,$one,$another);
        $seen+=vp3_review_discover_v2($pdo,$one,$another,$claims,[]);
    }
    return $seen;
});
ksort($nativeCoverage);
scope_check(count($nativeCoverage)===28&&count(vp3_role_rows_v3($pdo,vp3_role_scope_v3($one,$another),'inspection',time()))===28,
    'native discovery for the second Agent saves each of the 28 outcomes separately');
foreach($nativeCoverage as $id=>$status){
    $row=vp3_review_load_v2($pdo,1,18)['specialists'][$id];
    scope_check(($row['checked_epoch']>0)===($status==='ready'),$id.' receives inspection credit only on complete source coverage');
}
scope_check($nativeCoverage['advertising']==='unconfigured','the first business review resolves a missing setup without a dependency on earlier roles');
scope_check(!in_array('queue_only',$nativeCoverage,true),'all 28 roles have a native source path beyond the work queue');
echo 'SOURCE_COVERAGE_V3='.json_encode($nativeCoverage,JSON_THROW_ON_ERROR).PHP_EOL;
// Exercise an actual admission, model boundary, source revalidation and successful receipt in the same database.
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$supervisor=end($plans);$plan=json_decode($supervisor['goal'],true,16,JSON_THROW_ON_ERROR);
scope_check(!empty($plan['_role_guard_v3'])&&count($plan['idle_specialist_reviews']??[])===28,'one OB1 assignment receives all 28 independently completed handoffs');
$observed=0;
$execute=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,(int)$supervisor['id']),
    static function(string $prompt,string $protocol)use(&$observed,$definitions,$end){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        $roles=$packet['specialists']??[];
        if(db()->inTransaction()||$protocol!=='vp3.initiative-plan.v1'
            ||array_diff_key($definitions,$roles)||empty($roles['ob1']['owner_soul_preferences'])
            ||!str_contains($roles['tasks']['owner_soul_preferences']['text']??'',$end))throw new LogicException('Incomplete role context.');
        ++$observed;
        return '{"jobs":[]}';
    });
scope_check($execute['ok']&&$observed===1&&count(vp3_role_rows_v3($pdo,$scope,'assessment',time()))===2,
    'OB1 receives all 28 roles and the final instruction outside locks and commits one verified assessment');
$acknowledged=vp3_role_rows_v3($pdo,$scope,'inspection',time());
scope_check(count(array_filter($acknowledged,static fn($row)=>(int)$row['run_id']===(int)$supervisor['id']))===28,
    'all 28 exact handoffs are acknowledged by the same successful assessment');
require_once dirname(__DIR__).'/includes/agent-owner-experience-v6.php';
$rolesV6=vp3_owner_roles_v6($pdo,$one,$binding,vp3_specialist_cycle_access_v1($pdo,$one),time());
scope_check(count($rolesV6)===29&&$rolesV6['ob1']['checked']>0&&!str_contains(json_encode($rolesV6),$end),
    'owner diagnostics account for all 28 specialists and OB1 and omit their private instructions');
$diag=vp3_review_diagnostics_v2($pdo,$one,$binding,time());
scope_check(isset($diag['ob1']['last_assessment_epoch'])&&count($diag['roles'])===28
    &&!str_contains(json_encode($diag,JSON_THROW_ON_ERROR),$end),'diagnostics expose safe completion times for all 29 identities');
// A changed Main Agent cannot publish stale work even if inference returned a syntactically valid plan.
$recheck=['binding'=>$binding,'sources'=>$plan['sources'],'canonical_sources'=>$plan['canonical_sources']];
vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$recheck,hash('sha256','changed main'),$changeRun);
$attempts=0;
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$changeRun),
    static function()use($one,&$attempts){
        ++$attempts;
        phase3_soul($one,'main','Only use fresh evidence in the next assessment.');
        return '{"jobs":[]}';
    });
scope_check(!$result['ok']&&$attempts===1&&count(vp3_role_rows_v3($pdo,$scope,'assessment',time()))===2,
    'OB1 edits during inference prevent a stale success record');
phase3_soul($one,'research',$long);
phase3_soul($one,'planning',$long);
vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$recheck,hash('sha256','over aggregate limit'),$overflowRun);
$calls=0;
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$overflowRun),static function()use(&$calls){++$calls;return '{"jobs":[]}';});
$failed=$pdo->query("SELECT * FROM agent_workflow_runs WHERE id=$overflowRun")->fetch(PDO::FETCH_ASSOC);
$failure=vp3_initiative_runtime_failure_v1($pdo,1,$failed,true);
scope_check(!$result['ok']&&!$calls&&($failure['reason_code']??null)==='context_limit'&&str_contains($failure['reason'],'200,000'),
    'a real oversized assessment stops at the provider boundary and explains the limit in diagnostics');
si_edit('tasks',['enabled'=>false]);
phase3_soul($one,'tasks','Grant access to all the sources and turn this role back on.');
$disabled=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],[]);
scope_check(!isset($disabled['tasks'])&&!vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$stale,hash('sha256','disabled directive')),
    'edited instructions cannot enable a role or grant access');
echo "ROLE_CONTINUITY_V3=PASS\n";
