<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-specialist-discovery-v5.php';
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$closed=in_array('--closed',$argv,true);
$timed=in_array('--timed',$argv,true);
$roles=array_keys(vp3_specialist_catalog_v1());
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
    VALUES(170,NULL,'assistant','An earlier choice',?,?)")->execute([json_encode([
        'source'=>'agent_initiative','initiative_work'=>['agent_id'=>17],'initiative_followthrough_state'=>['state'=>'open'],
        'initiative_output'=>['type'=>'initiative_coordination','state'=>'needs_owner','question'=>'Choose an earlier action?',
            'evidence_revisions'=>['task:1'=>'old'],'situation_id'=>'other']]),gmdate('Y-m-d H:i:s',time()-180)]);
$draft=$pdo->prepare("INSERT INTO vp3_production_tasks_v1
    (id,owner_user_id,production_id,story_id,title,instructions,media_type,due_epoch,state,revision,assignment_revision,
    credential_hash,editor_revision,agent_id,conversation_id,created_epoch,updated_epoch)
    VALUES(?,1,?,?,'Unassigned shot','PRIVATE BRIEF','video',?,'draft',1,0,'',0,0,0,?,?)");
// A background test item ahead of every decision must remain on its full
// maintenance path, even when this minute has only one slot.
vp3_specialist_event_record_v1($pdo,1,'production','test','maintenance-only','maintenance-only',
    ['agent'=>17,'chat'=>170,'revision'=>$binding['revision']]);
$burst=in_array('--burst',$argv,true);
$cold=in_array('--first',$argv,true);
$sweep=$burst||$cold||in_array('--sweep',$argv,true);
$slots=$sweep&&!$timed&&!$burst?1:10;
if($cold){
    $pdo->exec("DELETE FROM agent_memory_items WHERE user_id=1 AND user_agent_id=17
        AND memory_type='initiative_sweep' AND (subject='specialist-work-cycle' OR subject LIKE 'specialist-review-v2:%')");
    scope_check(!vp3_specialist_cycle_read_v1($pdo,1,17),'New account has no reader clocks');
}elseif($sweep){
    // Start with all readers resting. Use the normal worker selection
    // predicate, with other accounts competing and no manual wake-ups.
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    $rest=vp3_specialist_cycle_read_v1($pdo,1,17);
    // In accelerated CI the rest of the team wakes between slots 5 and 6.
    $rest['next_review_epoch']=time()+($burst?14:300);
    foreach($roles as $role)$rest['specialists'][$role]['next_review_epoch']=$rest['next_review_epoch'];
    vp3_specialist_cycle_write_v1($pdo,$one,17,$rest);
    $pdo->commit();
}
$start=microtime(true);
$max=0;
for($i=0;$i<$slots;$i++){
    if($burst&&$i)time_sleep_until(max(time()+1.02,$start+3*$i));
    elseif($timed)time_sleep_until(max(microtime(true)+0.02,$start+60*$i));
    if(!$closed)$pdo->prepare("INSERT OR REPLACE INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
        ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
    if(!$sweep){
        // Exercise fresh native discovery. Set only the due time to isolate this
        // reader from the 28-role background rotation tested in its own suite.
        $state=vp3_specialist_cycle_read_v1($pdo,1,17);
        $state['specialists']['production']['next_review_epoch']=time()-1;
        $pdo->beginTransaction();
        vp3_initiative_owner_lock_v1($pdo,$one);
        vp3_specialist_cycle_write_v1($pdo,$one,17,$state);
        $pdo->commit();
    }
    if($sweep&&!$cold&&!$i){
        $now=time();
        $approval=static fn(array $progress):array=>vp3_review_capture_wake_v8($pdo,$one,$binding,$progress,$now);
        $pdo->beginTransaction();
        try{
            foreach([0,$now-60,$now+3601] as $n=>$when)
                $draft->execute([$ids(61+$n),$pid,$sid,$when,$now,$now]);
            scope_check(!$approval($rest),'Undated, elapsed and later drafts leave the reader asleep');
            $draft->execute([$ids(64),$pid,$sid,$now+600,$now,$now]);
            scope_check($approval($rest)===['production',0],'Fresh signal can request only a native review');
            foreach(['retry_epoch','lease'] as $field){
                $held=$rest;
                $held['specialists']['production'][$field]=$field==='lease'?str_repeat('a',32):$now+60;
                scope_check(!$approval($held),'An early review cannot override '.$field);
            }
            $pdo->prepare("UPDATE vp3_production_tasks_v1 SET conversation_id=999,agent_id=18 WHERE id=?")->execute([$ids(64)]);
            scope_check(!$approval($rest),'A different private Chat cannot wake this reader');
        }finally{$pdo->rollBack();}
    }
    $changed=microtime(true);
    $due=(int)$start+1800+120*$i;
    $draft->execute([$ids(11+$i),$pid,$sid,$due,time(),time()]);
    if($sweep){
        $scheduled=vp3_initiative_sweep_v1($pdo,5);
        $discovered=microtime(true);
        $observation=vp3_specialist_cycle_read_v1($pdo,1,17)['specialists'];
        scope_check(!$scheduled['failed']&&$observation['production']['checked_epoch']>=(int)$changed,
            'Worker discovered a new deadline without making the reader due');
        if(!$i&&!$cold)scope_check($observation['tasks']['next_review_epoch']===$rest['next_review_epoch'],
            'The deadline does not advance an unrelated reader');
        if($i===9)scope_check($observation['tasks']['attempt_epoch']>=(int)$start,
            'Ordinary review competes for service and receives a turn');
    }else{
        $claims=vp3_review_reserve_v2($pdo,$one,$binding,array_diff($roles,['production']));
        $observation=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
        $discovered=microtime(true);
        $scheduled=vp3_initiative_schedule_v1($pdo,$one,17,true,true);
    }
    $plans=scope_runs(1,17,'initiative.plan');
    $run=(int)(end($plans)['id']??0);
    if(!$run||$run===($previousRun??0))throw new RuntimeException('New deadline did not reach the planner.');
    $previousRun=$run;
    $result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
        static fn(string $prompt):string=>'{"jobs":[]}',allowDelivery:false);
    $reviewed=microtime(true);
    $counts=['failed'=>0];
    vp3_specialist_minute_v8($pdo,1,$counts);
    $stats=$counts['specialist_events'];
    $latency=microtime(true)-$changed;
    $max=max($max,$latency);
    $q=$pdo->prepare("SELECT m.id,m.message FROM vp3_owner_decisions_v6 d JOIN vp3_report_attention_v8 a ON d.decision_id=a.decision_id
        JOIN chat_messages m ON m.id=d.message_id AND m.conversation_id=d.chat_id
        WHERE d.run_id=? AND d.owner_id=1 AND d.agent_id=17 AND d.chat_id=170 AND a.deadline_epoch=? AND a.disposition='posted'");
    $q->execute([$run,$due]);
    $rows=$q->fetchAll();
    printf("Slot %d discover %.3fs review %.3fs save %.3fs\n",$i+1,$discovered-$changed,$reviewed-$changed,$latency);
    scope_check(isset($observation['production'])&&$result['ok']&&$stats['posted']===1&&count($rows)===1
        &&str_contains($rows[0]['message'],gmdate('M j, H:i',$due))&&!str_contains($rows[0]['message'],'PRIVATE')
        &&$latency<60,'One live decision in the linked Chat from an empty assessment');
    vp3_specialist_minute_v8($pdo,1,$counts);
    scope_check($counts['failed']===0&&$counts['specialist_events']['posted']===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM vp3_specialist_events_v1 WHERE kind='test' AND state='pending'")->fetchColumn()===1,
        'Repeated minute delivery produces no filler and leaves unrelated maintenance alone');
}
printf("SPECIALIST_PACE_V8=PASS %s Chat, %d decision%s, %.3fs worst source-to-save, %.3fs total\n",
    $closed?'closed':'open',$slots,$slots===1?'':'s',$max,microtime(true)-$start);
