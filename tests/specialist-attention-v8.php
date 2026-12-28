<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-specialist-discovery-v5.php';
require_once dirname(__DIR__).'/includes/agent-ob1-executive-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-specialist-reports-v1.php';
$timed=in_array('--threshold',$argv,true);
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$roles=array_keys(vp3_specialist_catalog_v1());
$now=time();
scope_check(count($roles)===28,'The role catalogue has exactly 28 specialists');
foreach([...$roles,'ob1'] as $role){
    $grant=$role==='ob1'||vp3_specialist_runtime_access_v1($pdo,$one,$role,true)['allowed'];
    $goal=['primary'=>'test:1','coordination_priority'=>'high','sources'=>['test:1'=>'one'],
        'coordination_route'=>['specialist'=>$role,'action'=>'ask']];
    $output=['question'=>'Who should handle this deadline?','evidence_revisions'=>['test:1'=>'one']];
    $evidence=['test:1'=>['specialist'=>$role,'priority'=>'high','revision'=>'one','due_at'=>gmdate('c',$now+600)]];
    scope_check(vp3_attention_coordination_v8($pdo,$one,$goal,$output,$evidence,$now),
        "A current scoped $role choice can receive priority consideration");
    $evidence['test:1']['priority']='normal';
    scope_check(!vp3_attention_coordination_v8($pdo,$one,$goal,$output,$evidence,$now),
        "A routine $role input cannot bypass a minute of spacing");
    scope_check(vp3_attention_priority_v8($role,$grant,true,true,true,$now+301,$now)==='critical'
        &&vp3_attention_priority_v8($role,$grant,true,true,true,$now+901,$now)==='high'
        &&vp3_attention_priority_v8($role,$grant,true,false,true,$now+301,$now)==='routine'
        &&vp3_attention_priority_v8($role,false,true,true,true,$now+301,$now)==='revoked'
        &&vp3_attention_priority_v8($role,$grant,false,true,true,$now+301,$now)==='unverified'
        &&vp3_attention_priority_v8($role,$grant,true,true,false,$now+301,$now)==='unchanged'
        &&vp3_attention_priority_v8($role,$grant,true,true,true,$now+301,$now,'low')==='owner_priority',
        "Review permission, change, consequence, confidence and preference for $role");
}

$inspect=static function()use($pdo,$one,$binding,$roles):array{
    $claims=vp3_review_reserve_v2($pdo,$one,$binding,array_diff($roles,['production']));
    $observations=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
    $coverage=[];
    $reports=vp3_creative_decisions_v5(vp3_creative_reports_v5($pdo,$one,$binding,$coverage));
    scope_check(isset($observations['production'])&&count($reports)>0,'The native production reader verified current shots');
    return $reports;
};
$accept=static function(array $reports,int $run,int $size=2)use($pdo,$one,$binding,$scope):array{
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    $now=time();
    vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>$reports],$now);
    $stamp=vp3_role_epoch_v3($one,'production',vp3_specialist_runtime_access_v1($pdo,$one,'production',true));
    $selected=vp3_role_select_v3($pdo,$one,$binding,$reports,['production'=>$stamp],'ob1',$size);
    vp3_role_accept_v3($pdo,$scope,array_values($selected),'ob1',$now,$run);
    vp3_owner_reviewed_v6($pdo,$one,$binding,$selected,$reports,$run,$now);
    $pdo->commit();
    return $selected;
};
$add(2,'Second private shot');
$add(3,'Third private shot');
$reports=$inspect();
$first=$accept($reports,800);
scope_check(count($first)===2&&count($reports)===3,'Only two of three reviews fit');
scope_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_report_attention_v8 WHERE disposition='private' AND due_epoch>reviewed_epoch")->fetchColumn()===2,
    'Both private decisions record a bounded review');
scope_check(count($accept($reports,801))===1&&!$accept($reports,802),'The third remains owed, and the next empty plan consumes nothing');
scope_check(!(int)$pdo->query("SELECT COUNT(*) FROM vp3_specialist_events_v1 WHERE kind='report_decision'")->fetchColumn(),'No deadline means no speculative question');
$pdo->prepare("INSERT INTO vp3_production_tasks_v1
    (id,owner_user_id,production_id,story_id,title,instructions,media_type,due_epoch,state,revision,assignment_revision,
    credential_hash,editor_revision,agent_id,conversation_id,created_epoch,updated_epoch)
    VALUES(?,1,?,?,'Opening wide shot','DO NOT COPY','video',?,'draft',1,0,'',0,0,0,?,?)")
    ->execute([$ids(11),$pid,$sid,$timed?time()+3605:$now+2400,$now,$now]);
$refresh=static function()use($pdo,$one):void{
    $state=vp3_specialist_cycle_read_v1($pdo,1,17);
    $state['specialists']['production']['next_review_epoch']=time()-1;
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    vp3_specialist_cycle_write_v1($pdo,$one,17,$state);
    $pdo->commit();
};
$refresh();
$updated=$inspect();
if($timed){
    $accepted=$accept($updated,803);
    $scope=vp3_role_scope_v3($one,$binding);
    $key=vp3_owner_key_v6($scope,'production','report',current($accepted));
    $q=$pdo->prepare('SELECT * FROM vp3_report_attention_v8 WHERE decision_id=?');
    $q->execute([$key]);$queued=$q->fetch();
    scope_check($queued['basis']==='monitor'&&(int)$queued['due_epoch']>time(),'Non-urgent facts have a future consideration point');
    scope_check(vp3_specialist_events_drain_v1($pdo,25)['posted']===0,'No question before the threshold');
    time_sleep_until((float)$queued['due_epoch']+0.10);
    $prior=count(scope_runs(1,17,'initiative.plan'));
    $observed=[];
    vp3_initiative_specialist_reports_v1($pdo,$one,$binding,[],$observed,true);
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    vp3_role_stage_v3($pdo,$one,$binding,$observed,time());
    $pdo->commit();
    $q->execute([$key]);$changed=$q->fetch();
    scope_check($changed['disposition']==='pending'&&$changed['eligible_epoch']===$queued['due_epoch'],'Timed recheck independently moves the same unassigned shot to pending');
    $summary=['failed'=>0];
    vp3_specialist_minute_v8($pdo,3,$summary);
    scope_check($summary['specialist_events']['posted']===1&&$prior===count(scope_runs(1,17,'initiative.plan')),'No new planner run is required when time changes the priority');
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    vp3_role_stage_v3($pdo,$one,$binding,$observed,time());
    $pdo->commit();
    scope_check(vp3_specialist_events_drain_v1($pdo,25)['posted']===0,'The same report never posts twice');
    foreach($roles as $role){
        si_edit($role,['enabled'=>false]);
        $gate=vp3_attention_coordination_v8($pdo,$one,['primary'=>'test:1','coordination_priority'=>'high','sources'=>['test:1'=>'one'],
            'coordination_route'=>['specialist'=>$role,'action'=>'ask']],
            ['question'=>'Who should handle this deadline?','evidence_revisions'=>['test:1'=>'one']],
            ['test:1'=>['specialist'=>$role,'priority'=>'high','revision'=>'one','due_at'=>gmdate('c',time()+600)]],time());
        scope_check(!$gate,'Revoked '.$role);
    }
    echo "SPECIALIST_THRESHOLD_V8=PASS (native timed recheck and 28 live control changes)\n";
    exit(0);
}
scope_check(count($accept($updated,803))===1,'Only the changed shot receives a new receipt');
$stats=vp3_specialist_events_drain_v1($pdo,10);
$event=$pdo->query("SELECT * FROM vp3_specialist_events_v1 WHERE kind='report_decision'")->fetch();
$details=vp3_owner_rows_v6($pdo,$scope,time(),vp3_owner_event_id_v6($event));
scope_check($details[0]['attention']==='posted'&&(int)$details[0]['deadline']===$now+2400,'Owner diagnostics link the decision and deadline');
scope_check($stats['posted']===1&&$event['state']==='posted'&&$event['message_id']>0,'A separate review delivers a choice to the original private Main Feed');
$post=$pdo->query("SELECT * FROM chat_messages WHERE id=".(int)$event['message_id'])->fetch();
$context=json_decode($post['context_json'],true,32,JSON_THROW_ON_ERROR);
scope_check(str_contains($post['message'],gmdate('M j, H:i',$now+2400))&&str_contains($post['message'],'who can take it?')
    &&!str_contains(json_encode($post),'DO NOT COPY')&&!str_contains(json_encode($post),'Opening wide shot')
    &&$context['owner_decision_id']===vp3_owner_event_id_v6($event),'The permission, deadline and receipt survive without copying private notes');
scope_check(vp3_owner_alert_current_v6($pdo,$event,$one,time())&&!vp3_owner_alert_current_v6($pdo,$event,$two,time()),
    'Only the entitled user can receive the current alert');
scope_check(!$accept($updated,804)&&!vp3_specialist_events_drain_v1($pdo,10)['posted'],'An empty replay cannot repeat this question');
$pdo->exec("UPDATE vp3_production_tasks_v1 SET revision=revision+1,due_epoch=due_epoch+600");
scope_check(!vp3_owner_alert_current_v6($pdo,$event,$one,time())
    &&vp3_specialist_event_history_v1($pdo,$one,17,170,$post,$context)!==$post['message'],'A changed source suppresses stale history and a late alert');
require_once dirname(__DIR__).'/includes/agent-coordination-chat-v1.php';
scope_check(vp3_attention_archived_text_v8($pdo,$event,$one)===$post['message']
    &&vp3_attention_archived_text_v8($pdo,$event,$two)===null
    &&vp3_attention_archived_text_v8($pdo,array_replace($event,['message_id'=>(int)$post['id']+1]),$one)===null,
    'Only the original owner and linked post can recover the exact production deadline');
$archivedPost=vp3_coordination_chat_history_v1($pdo,$one,17,170,[$post],true)[0];
$archivedContext=json_decode($archivedPost['context_json'],true,32,JSON_THROW_ON_ERROR);
scope_check(str_contains($archivedPost['message'],$post['message'])&&($archivedContext['specialist_history_v1']??false)===true
    &&!isset($archivedContext['priority_opportunity'])&&!isset($archivedContext['priority_adjustment'])
    &&!str_contains(json_encode($archivedPost),'DO NOT COPY')&&!str_contains(json_encode($archivedPost),'Opening wide shot'),
    'The changed production deadline remains readable as history with no live priority flags or private notes');
$pdo->beginTransaction();
$pdo->prepare("DELETE FROM vp3_report_attention_v8 WHERE decision_id=?")->execute([$context['owner_decision_id']]);
$copyPost=vp3_coordination_chat_history_v1($pdo,$one,17,170,[$post],true)[0];
scope_check(isset($context['specialist_copy_v1'])&&str_contains($copyPost['message'],$post['message'])
    &&!str_contains($copyPost['context_json'],'specialist_copy_v1'),'The saved deadline survives review cleanup without exposing the envelope');
$pdo->rollBack();
$refresh();
$next=$inspect();
scope_check(count($accept($next,805))===1,'An actual deadline change is considered again');
$pdo->exec("INSERT INTO vp3_owner_quiet_v6 VALUES(1,17,170,'".$binding['revision']."',0,1439,'UTC',1)");
if(gmdate('H:i')==='23:59')$pdo->exec("UPDATE vp3_owner_quiet_v6 SET start_minute=1438,end_minute=1");
scope_check(!vp3_specialist_events_drain_v1($pdo,10)['posted']&&$pdo->query(
    "SELECT COUNT(*) FROM vp3_report_attention_v8 WHERE basis='quiet'")->fetchColumn()==1,'Quiet time holds the new choice');
$pdo->exec("DELETE FROM vp3_owner_quiet_v6");
$pdo->exec("UPDATE vp3_specialist_events_v1 SET next_epoch=0 WHERE state='pending'");
si_edit('production',['enabled'=>false]);
scope_check(!vp3_specialist_events_drain_v1($pdo,10)['posted']&&!vp3_owner_alert_current_v6($pdo,$event,$one,time()),
    'Revocation before dispatch suppresses the pending question');
scope_check(vp3_attention_archived_text_v8($pdo,$event,$one)===null&&vp3_attention_archived_text_v8($pdo,$event,$one,$context)===null,
    'Revoking Production access also blocks the archived deadline');
echo "SPECIALIST_ATTENTION_V8=PASS (28 specialists + OB1 policy, production deadline, privacy, quiet time and revocation)\n";
