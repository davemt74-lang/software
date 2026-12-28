<?php
declare(strict_types=1);

// Native policy, owner/Agent boundaries, source readers, queue, claimant and receipts.
require __DIR__.'/agent-initiative-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-top-of-mind-v1.php';
require_once dirname(__DIR__).'/includes/agent-brain-soul-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-task-history-v1.php';
require_once dirname(__DIR__).'/includes/agent-brain-owner-context-v1.php';
$cycleChecks=0;
function cycle_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);++$GLOBALS['cycleChecks'];echo 'PASS '.$label.PHP_EOL;}
function cycle_tick(PDO $pdo,array $user,array $policy,int $now):array{
    return vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($policy),static function()use($pdo,$user,$policy,$now):array{
        $pdo->beginTransaction();
        try{vp3_initiative_owner_lock_v1($pdo,$user);$state=vp3_specialist_cycle_tick_v1($pdo,$user,$policy,$now);$pdo->commit();return $state;}
        catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    });
}
$principal=vp3_agent_chat_principal_v380($user,null);
vp3_initiative_chat_v1($pdo,$user,$principal,['conversation_id'=>42],'on',null);
$policy=vp3_initiative_policy_v1($user,0);$now=time();
$pdo->exec("DELETE FROM agent_workflow_events; DELETE FROM agent_workflow_receipts; DELETE FROM agent_workflow_actions; DELETE FROM agent_workflow_runs;
    DELETE FROM agent_memory_items WHERE memory_type='initiative_sweep' AND (subject='specialist-work-cycle' OR subject LIKE 'specialist-review-v2:%')");
$runtimeTypes=['job_execution','initiative_policy','initiative_sweep','cognitive_state'];
$fallbackBefore=agent_brain_context($user,'unmatched-specialist-regression',1,false,$runtimeTypes);
$strictBefore=agent_brain_context($user,'Specialist work discovery checkpoint',1,true,$runtimeTypes);
$initial=cycle_tick($pdo,$user,$policy,$now);
cycle_check(agent_brain_context($user,'unmatched-specialist-regression',1,false,$runtimeTypes)===$fallbackBefore
    &&agent_brain_context($user,'Specialist work discovery checkpoint',1,true,$runtimeTypes)===$strictBefore,
    'operational specialist checkpoints cannot become their own evidence or crowd native strict/fallback Brain recall limits');
cycle_check(count($initial['specialists'])===count(vp3_specialist_catalog_v1())&&$initial['due']===[],
    'the server initializes every admitted specialist without inventing work or an elapsed idle period');
cycle_check($initial['next_review_epoch']===$now+300,'first work discovery is due after five minutes of specialist rest');
$saved=vp3_specialist_cycle_read_v1($pdo,1,0);
cycle_check($saved['owner_user_id']===1&&$saved['agent_id']===0&&$saved['specialists']['research']['idle_since_epoch']===$now,
    'native memory stores an exact owner/Agent checkpoint durably');
cycle_check(vp3_specialist_cycle_read_v1($pdo,2,0)===[]&&vp3_specialist_cycle_read_v1($pdo,1,7)===[],
    'another account or Agent cannot borrow the resting clock');
$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
$pdo->exec('PRAGMA query_only=ON');
$rows=vp3_specialist_cycle_present_v1($pdo,$user,0,42,$policy,[],[],$now+299,true);
vp3_specialist_cycle_read_v1($pdo,1,0);
$pdo->exec('PRAGMA query_only=OFF');
cycle_check((int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before&&array_column($rows,null,'id')['research']['work_cycle']['idle_since_epoch']===$now,
    'opening and refreshing Top of Mind is strictly read-only and does not reset specialist inactivity');
cycle_check(!vp3_specialist_cycle_due_v1($pdo,$user,0,$now+299)&&vp3_specialist_cycle_due_v1($pdo,$user,0,$now+300),
    'the real durable checkpoint distinguishes 299 seconds from the five-minute boundary');
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(42,1,'user','An unrelated message')")->execute();
$due=cycle_tick($pdo,$user,$policy,$now+300);
cycle_check(in_array('research',$due['due'],true)&&$due['specialists']['research']['idle_since_epoch']===$now,
    'typing elsewhere does not postpone a specialist’s work discovery');
cycle_check($due['specialists']['research']['checked_epoch']===0&&$due['specialists']['research']['next_review_epoch']===$now+300,
    'becoming due preserves the deadline and leaves the inspection unverified');
cycle_check(cycle_tick($pdo,$user,$policy,$now+301)['due']===$due['due'],
    'a repeated eligibility read cannot hide unclaimed work');

$permission=vp3_specialist_runtime_access_v1($pdo,$user,'research',true);
$access=['research'=>$permission];
$old=['research'=>$due['specialists']['research']];
$denied=$permission;$denied['allowed']=false;$denied['reason']='on_request_only';
$paused=vp3_specialist_cycle_reduce_v1($old,['research'=>$denied],[],$now+700);
cycle_check($paused['due']===[]&&$paused['specialists']['research']['outcome']==='on_request',
    'explicit on-request mode prevents autonomous discovery');
$denied['reason']='user_disabled';
cycle_check(vp3_specialist_cycle_reduce_v1($old,['research'=>$denied],[],$now+700)['specialists']['research']['outcome']==='paused',
    'disabled, revoked or unavailable specialist access cannot become automatic work');
$changed=$permission;$changed['generation']++;
$fresh=vp3_specialist_cycle_reduce_v1($old,['research'=>$changed],[],$now+700);
cycle_check($fresh['due']===[]&&$fresh['specialists']['research']['idle_since_epoch']===$now+700,
    'a changed permission generation starts a new review period instead of replaying old authority');
$freshWithHistory=vp3_specialist_cycle_reduce_v1($old,['research'=>$changed],
    ['research'=>['last_work_epoch'=>$now-500,'pending'=>false]],$now+700);
cycle_check($freshWithHistory['due']===[]&&$freshWithHistory['specialists']['research']['idle_since_epoch']===$now+700,
    'old historical work cannot backdate the fresh resting period after a permission change');
$busy=vp3_specialist_cycle_reduce_v1($old,$access,['research'=>['pending'=>true,'last_work_epoch'=>$now+450]],$now+700);
cycle_check($busy['due']===['research']&&$busy['specialists']['research']['pending'],
    'native work remains visible while independent discovery is still due');
$finished=vp3_specialist_cycle_reduce_v1($busy['specialists'],$access,['research'=>['pending'=>false,'last_work_epoch'=>$now+650]],$now+700);
cycle_check($finished['specialists']['research']['idle_since_epoch']===$now+650&&$finished['specialists']['research']['next_review_epoch']===$now+300,
    'completion changes work history without delaying discovery');

foreach(vp3_specialist_catalog_v1() as $id=>$definition){
    $outline=vp3_specialist_operating_outline_v1($id);
    $soul=agent_brain_soul_default_v1($definition['soul_role']);
    cycle_check(count($outline['sequence'])===3&&strlen($outline['onboarding'])>35
        &&$outline['budget']['max_new_tasks_per_review']===vp3_initiative_limits_v1()['max_jobs']&&str_contains($soul,'Default operating outline')
        &&str_contains($soul,$outline['objective'])&&strlen($soul)>1800,
        $definition['label'].' has a substantive packaged Soul, onboarding, sequence, bounded budget and access limits');
}
cycle_check(count(array_unique(array_column(VP3_SPECIALIST_STARTERS_V1,'specialist')))===count(vp3_specialist_catalog_v1()),
    'every specialist has a one-time onboarding introduction in the existing native invitation lane');

$coverage=[];$evidence=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),false,[],$coverage,['calendar:event:42'],0);
$source=$evidence['calendar:event:42'];$ids=[];
for($i=0;$i<7;$i++){
    $goal=['binding'=>$policy,'sources'=>['calendar:event:42'=>$source['revision']],
        'canonical_sources'=>['calendar:event:42'=>$source['canonical_source_revision']??$source['revision']],
        'tool'=>'calendar.read','primary'=>'calendar:event:42','focus'=>'PRIVATE unverified task title '.$i,'report'=>false];
    cycle_check(vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',$goal,hash('sha256','recent-cycle-task-'.$i),$runId),
        'a real native assignment is admitted for task history '.$i);
    $ids[]=$runId;
}
$history=vp3_specialist_recent_tasks_v1($pdo,$user,0,42,[],$now+700);
cycle_check(array_column($history['planning'],'run_id')===array_reverse(array_slice($ids,-5)),
    'each specialist returns exactly its five newest assignments in stable chronological order');
cycle_check(!str_contains(json_encode($history),'PRIVATE')&&$history['planning'][0]['last_engagement_epoch']===null,
    'unverified objectives stay private and a task with no engagement is reported honestly');
require_once dirname(__DIR__).'/includes/agent-activity-hub-v1.php';
$pageBinding=vp3_catch_up_page_binding_v1($user);
$hub=vp3_agent_activity_hub_request_v1($pdo,$user,'GET','0','42',$pageBinding,'task_history');
$rows=array_column($hub['specialists'],null,'id');
cycle_check($hub['view']==='task_history'&&$hub['sections']===[]
    &&array_column($rows['planning']['recent_tasks'],'run_id')===array_reverse(array_slice($ids,-5))
    &&$rows['ob1']['task_history']['state']==='empty'&&!str_contains(json_encode($hub),'PRIVATE'),
    'the independent Activity read returns native tasks and verified empty OB1 history without overview dependencies');
$rejected=false;
try{vp3_agent_activity_hub_request_v1($pdo,$user,'GET','0','999999',$pageBinding,'task_history');}
catch(RuntimeException $e){$rejected=in_array($e->getCode(),[403,404],true);}
cycle_check($rejected,'a history-only request cannot select an unauthorized Chat');
// Damage one row, then the shared store. Never manufacture new tasks out of monitoring.
$historyCheck=static function()use($pdo,$user,$policy,$now){
    $issues=[];
    return array_column(vp3_specialist_cycle_present_v1($pdo,$user,0,42,$policy,[],[],$now+700,true,$issues),null,'id');
};
$pdo->beginTransaction();
try{
    $pdo->exec("UPDATE agent_workflow_runs SET created_at='9999-13-40 82:17:00' WHERE id=".$ids[6]);
    $v=$historyCheck();
    cycle_check($v['planning']['task_history']['state']==='partial'&&count($v['planning']['recent_tasks'])===4
        &&$v['tasks']['task_history']['state']==='empty'&&!$v['tasks']['recent_tasks']
        &&strlen($v['planning']['task_history']['trace'])===12,'One damaged task leaves verified siblings and a genuine empty history intact');
    $pdo->exec("ALTER TABLE agent_workflow_actions RENAME TO fixture_actions_unavailable");
    $v=$historyCheck();
    cycle_check(!isset($v['planning']['recent_tasks'])&&$v['planning']['task_history_unavailable']
        &&$v['tasks']['task_history']['state']==='unavailable'&&!str_contains(json_encode($v),'fixture_actions'),
        'Shared outage exposes a safe trace without old tasks, SQL or a false empty state');
}finally{$pdo->rollBack();}
$v=$historyCheck();
cycle_check($v['planning']['task_history']['state']==='ready'
    &&array_column($v['planning']['recent_tasks'],'run_id')===array_reverse(array_slice($ids,-5)),
    'Restored history shows five exact authorized assignment IDs');
$grants=vp3_specialist_cycle_access_v1($pdo,$user,false);$grants['planning']['allowed']=false;
$issues=[];$denied=vp3_history_view_v8($pdo,$user,0,42,$policy,$grants,[],$now,$issues);
cycle_check(!isset($denied['planning'])&&isset($denied['tasks']),'Denied history has no rows or timestamps');
// A failed progress read must leave independently verified, permitted tasks readable.
$pdo->beginTransaction();
try{
    $pdo->exec("DELETE FROM agent_memory_items WHERE subject LIKE 'specialist-review-v2:%' AND user_id=1");
    $pdo->exec("UPDATE agent_memory_items SET metadata_json='bad' WHERE subject='specialist-work-cycle' AND user_id=1");
    $issues=[];
    $visible=array_column(vp3_specialist_cycle_present_v1($pdo,$user,0,42,$policy,[],[],$now+700,true,$issues),null,'id');
    cycle_check(isset($issues['cycle']) && !isset($visible['planning']['work_cycle'])
        && array_column($visible['planning']['recent_tasks'],'run_id')===array_reverse(array_slice($ids,-5)),
        'a failed specialist checkpoint leaves scoped history readable without fabricating an inspection');
}finally{$pdo->rollBack();}
$engaged=$ids[4];
agent_workflow_event_v1400($pdo,1,$engaged,'initiative_owner_decision','completed','completed','owner','Actual linked owner decision.');
$eventId=(int)$pdo->lastInsertId();
$pdo->prepare('UPDATE agent_workflow_events SET created_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',$now+20),$eventId]);
agent_workflow_event_v1400($pdo,1,$ids[6],'approved','queued','approved','scheduler','Automatic approval.');
agent_workflow_event_v1400($pdo,1,$ids[5],'progress','executing','executing','owner','Not a task engagement action.');
$history=vp3_specialist_recent_tasks_v1($pdo,$user,0,42,[],$now+700);
$byRun=array_column($history['planning'],null,'run_id');
cycle_check($byRun[$engaged]['last_engagement_epoch']===$now+20&&$byRun[$ids[6]]['last_engagement_epoch']===null
    &&$byRun[$ids[5]]['last_engagement_epoch']===null,
    'only a linked owner reply or task action starts its engagement clock; scheduler and status events do not');
cycle_check(vp3_specialist_recent_tasks_v1($pdo,$user,0,43,[],$now+700)===[]
    &&vp3_specialist_recent_tasks_v1($pdo,['id'=>2],0,42,[],$now+700)===[]
    &&vp3_specialist_recent_tasks_v1($pdo,$user,7,42,[],$now+700)===[],
    'recent task metadata and engagement timestamps remain isolated by account, Agent and conversation');
$pdo->prepare('UPDATE agent_workflow_events SET created_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',$now+800),$eventId]);
cycle_check(array_column(vp3_specialist_recent_tasks_v1($pdo,$user,0,42,[],$now+700)['planning'],null,'run_id')[$engaged]['last_engagement_epoch']===null,
    'a malformed future engagement timestamp cannot create negative elapsed time');

$claim=agent_job_claim_run_v1900($pdo,$user,$ids[6],'cloud',agent_worker_cloud_worker_id_v1910(1),180);
agent_job_heartbeat_v1900($pdo,$user,$ids[6],(int)$claim['action']['id'],$claim['lease_token'],35,'Researching the selected source.',240);
$liveTasks=vp3_specialist_recent_tasks_v1($pdo,$user,0,42,[],$now);
cycle_check($liveTasks['planning'][0]['state']==='working'&&$liveTasks['planning'][0]['phase']==='researching',
    'Thinking/Researching phases require the native active action and an unexpired worker lease');
$pdo->prepare('UPDATE agent_workflow_runs SET lease_expires_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',$now-1),$ids[6]]);
$expired=vp3_specialist_recent_tasks_v1($pdo,$user,0,42,[],$now)['planning'][0];
cycle_check($expired['state']==='interrupted'&&$expired['phase']===null,'an expired lease cannot remain visually active');
$activity=vp3_specialist_task_activity_v1($pdo,1,0);
cycle_check($activity['planning']['pending']&&$activity['planning']['last_work_epoch']>0,
    'the resting clock reads actual native work checkpoints, independent of the browser');
$planningPermission=vp3_specialist_runtime_access_v1($pdo,$user,'planning',true);
$superseded=vp3_specialist_task_activity_v1($pdo,1,0,['planning'=>$planningPermission],
    array_replace($policy,['revision'=>'superseded-chat-binding']));
cycle_check(!$superseded['planning']['pending']&&$superseded['planning']['last_work_epoch']===0,'queued work from a different Chat binding cannot prevent current specialist discovery');
$planningPermission['ready']=true;$planningPermission['generation']++;
$revoked=vp3_specialist_task_activity_v1($pdo,1,0,['planning'=>$planningPermission],$policy);
cycle_check(!$revoked['planning']['pending']&&$revoked['planning']['last_work_epoch']===0,'queued work from an obsolete permission generation cannot keep a specialist permanently waiting');

vp3_initiative_in_scope_v1($user,0,static function()use($pdo,$user,$policy,$due,$now):void{
    $pdo->beginTransaction();
    vp3_specialist_cycle_assigned_v1($pdo,$user,$policy,$due,98765);
    vp3_specialist_cycle_complete_v1($pdo,$user,$policy,98764,[], $now+400);
    cycle_check(vp3_specialist_cycle_read_v1($pdo,1,0)['specialists']['research']['outcome']==='review_queued',
        'a different assessment cannot acknowledge a specialist review');
    vp3_specialist_cycle_complete_v1($pdo,$user,$policy,98765,['research'=>true],$now+400);
    $state=vp3_specialist_cycle_read_v1($pdo,1,0);
    cycle_check($state['specialists']['research']['outcome']==='work_found'&&$state['specialists']['tasks']['assignment']==='unassigned'&&$state['specialists']['tasks']['checked_epoch']===0,
        'assessment admission and no assignment both leave the inspection clock unchanged');
    $pdo->commit();
});
$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();$pdo->exec('PRAGMA query_only=ON');
vp3_specialist_cycle_present_v1($pdo,$user,0,42,$policy,[],[],$now+700,true);
$pdo->exec('PRAGMA query_only=OFF');
cycle_check((int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before,
    'task history and live elapsed clocks require no status-read writes, model calls or queue mutation');

// Exercise the actual planner/claimant/commit path, not just a prompt instruction about task budgets.
$pdo->exec("UPDATE agent_workflow_runs SET status='cancelled'; UPDATE agent_workflow_actions SET status='cancelled'");
require_once dirname(__DIR__).'/includes/agent-reminders-v1.php';
reminder_schema_v1($pdo);$at=gmdate('Y-m-d H:i:s',time()-60);$stamp=gmdate('Y-m-d H:i:s');
$pdo->prepare("INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,status,conversation_id,created_at,updated_at)
    VALUES(9001,1,'Verify launch supplies','UTC',?,'none','chat',?,'active',42,?,?)")->execute([$at,$at,$stamp,$stamp]);
$coverage=[];$inputs=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),false,[],
    $coverage,['calendar:event:42','reminder:9001'],0);
cycle_check(count($inputs)===2,'two independently verified planning sources are available to the real worker');
$planGoal=['binding'=>$policy,'sources'=>array_column($inputs,'revision','ref'),
    'canonical_sources'=>array_map(static fn(array $source):string=>$source['canonical_source_revision']??$source['revision'],$inputs),
    'idle_specialist_reviews'=>['planning']];
cycle_check(vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$planGoal,hash('sha256','idle-review-worker-proof'),$planRun),
    'a due review enters the existing native Initiative queue');
vp3_initiative_in_scope_v1($user,0,static function()use($pdo,$user,$policy,$due,$planRun):void{
    $pdo->beginTransaction();$review=$due;$review['due']=['planning'];
    vp3_specialist_cycle_assigned_v1($pdo,$user,$policy,$review,$planRun);$pdo->commit();
});
$claim=agent_job_claim_run_v1900($pdo,$user,$planRun,'cloud',agent_worker_cloud_worker_id_v1910(1),180);
$modelCalls=0;
$completed=vp3_initiative_execute_v1($pdo,$user,$claim,static function(string $prompt,string $protocol)use(&$modelCalls,$inputs):string{
    $modelCalls++;$request=json_decode($prompt,true,24,JSON_THROW_ON_ERROR);
    cycle_check($protocol==='vp3.initiative-plan.v1'&&isset($request['idle_work_review'])
        &&$request['specialists']['planning']['idle_review_due']===true
        &&$request['specialists']['planning']['operating_outline']['budget']['max_new_tasks_per_review']===vp3_initiative_limits_v1()['max_jobs'],
        'the actual model request receives the due specialist and bounded operational outline');
    $jobs=[];
    foreach(array_keys($inputs) as $ref)$jobs[]=['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],
        'focus'=>'Review this verified planning source.','report'=>false];
    return json_encode(['jobs'=>$jobs],JSON_THROW_ON_ERROR);
});
$children=$pdo->prepare("SELECT COUNT(*) FROM agent_workflow_runs WHERE owner_user_id=1 AND source_kind='agent_initiative'
    AND capability_key='initiative.prepare' AND CAST(JSON_EXTRACT(goal,'$.ob1_assessment_run_id') AS CHAR)=?");
$children->execute([(string)$planRun]);
cycle_check($completed['ok']&&$modelCalls===1&&(int)$children->fetchColumn()===2,
    'one real OB1 assessment admits two distinct Planning tasks within the same job budget');
$childIds=$pdo->query("SELECT id FROM agent_workflow_runs WHERE CAST(JSON_EXTRACT(goal,'$.ob1_assessment_run_id') AS CHAR)='$planRun' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$claims=array_map(static fn($id)=>agent_job_claim_run_v1900($pdo,$user,(int)$id,'cloud',agent_worker_cloud_worker_id_v1910(1),180),$childIds);
cycle_check(count(array_filter($claims))===2&&$claims[0]['run_id']!==$claims[1]['run_id'],
    'two separate worker claims for one specialist coexist before the first completes');
$liveHistory=vp3_specialist_recent_tasks_v1($pdo,$user,0,42,[],time());
cycle_check(count(array_intersect($childIds,array_column(array_filter($liveHistory['planning'],static fn($t)=>$t['state']==='working'),'run_id')))===2,
    'both running Planning jobs have distinct live entries in Recent tasks');
cycle_check(vp3_specialist_cycle_read_v1($pdo,1,0)['specialists']['planning']['outcome']==='work_found',
    'the native completion receipt acknowledges the exact specialist review');

$newUser=['id'=>2,'is_active'=>1];
$pdo->exec("DELETE FROM chat_messages WHERE conversation_id=43 AND role='user'");
vp3_initiative_chat_v1($pdo,$newUser,vp3_agent_chat_principal_v380($newUser,null),['conversation_id'=>43],'on',null);
$newPolicy=vp3_initiative_policy_v1($newUser,0);
cycle_tick($pdo,$newUser,$newPolicy,time());
cycle_check(!vp3_casual_starter_may_offer_v1($pdo,$newUser,43,[]),
    'creating a Chat alone cannot fabricate a verified inspection');
$newCheckpoint=vp3_specialist_cycle_read_v1($pdo,2,0);
$candidate=&$newCheckpoint['specialists']['tasks'];
$candidate['next_review_epoch']=time();
$token=vp3_review_claim_v2($candidate,time());
$proof=vp3_review_result_v2('tasks',['coverage'=>['tasks'=>'ready'],'items'=>[]]);
cycle_check(vp3_review_finish_v2($candidate,$token,$proof,time()),'the worker completes a real check for a brand-new Chat');
unset($candidate);
vp3_initiative_in_scope_v1($newUser,0,static function()use($pdo,$newUser,$newCheckpoint):void{
    $pdo->beginTransaction();vp3_specialist_cycle_write_v1($pdo,$newUser,0,$newCheckpoint);$pdo->commit();
});
cycle_check(!vp3_casual_starter_may_offer_v1($pdo,$newUser,43,[],'starter-gmail'),
    'Tasks finishing its first inspection cannot unlock a Gmail invitation');
cycle_check(vp3_casual_starter_may_offer_v1($pdo,$newUser,43,[],'starter-tasks'),
    'the first verified inspection can unlock its own introduction without an idle timer');
foreach($newCheckpoint['specialists'] as &$row)$row['idle_since_epoch']=time()-301;
unset($row);
vp3_initiative_in_scope_v1($newUser,0,static function()use($pdo,$newUser,$newCheckpoint):void{
    $pdo->beginTransaction();vp3_specialist_cycle_write_v1($pdo,$newUser,0,$newCheckpoint);$pdo->commit();
});
cycle_check(vp3_casual_starter_may_offer_v1($pdo,$newUser,43,[]),
    'the server-owned five-minute interval can begin new-account onboarding without a prior Chat command');
$introScope=vp3_agent_activity_scope_v1($pdo,$newUser,0,43);
$gmailIntro=static fn()=>vp3_casual_checkin_sources_v1($pdo,$introScope,$newPolicy,['casual:starter-gmail'],
    new DateTimeImmutable('now',new DateTimeZone('UTC')),usePosted:false,allowStartersWithPrivateWork:true);
cycle_check(isset($gmailIntro()['items']['casual:starter-gmail']),
    'Gmail setup is available before mailbox or draft storage exists');
$pdo->exec("CREATE TABLE agent_connections_v1(id INTEGER PRIMARY KEY,owner_user_id INTEGER,provider TEXT,status TEXT,send_enabled INTEGER);
    CREATE TABLE agent_connection_email_drafts_v1(id INTEGER PRIMARY KEY);
    INSERT INTO agent_connections_v1 VALUES(1,1,'gmail','connected',1)");
cycle_check(isset($gmailIntro()['items']['casual:starter-gmail']),
    'installed global Gmail tables and another owner’s mailbox cannot block private new-account setup');

$pdo->prepare("UPDATE agent_memory_items SET metadata_json='{}' WHERE memory_type='initiative_sweep' AND subject='specialist-work-cycle'")->execute();
$rebuilt=cycle_tick($pdo,$user,$policy,$now+900);
cycle_check(isset($rebuilt['specialists']['planning'])&&$rebuilt['specialists']['planning']['checked_epoch']===0,
    'a broken index can be rebuilt from independently verified role records without inventing checks');
$pdo->exec("DELETE FROM agent_memory_items WHERE subject LIKE 'specialist-review-v2:%';
    UPDATE agent_memory_items SET metadata_json='{}' WHERE subject='specialist-work-cycle'");
try{cycle_tick($pdo,$user,$policy,$now+900);throw new LogicException('Expected a corrupt checkpoint rejection.');}
catch(RuntimeException $error){cycle_check($error->getCode()===503,'if neither storage format is readable the scheduler fails closed');}
echo "SPECIALIST_WORK_CYCLE_V1=PASS ($cycleChecks cases)\n";
