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
$start=microtime(true);
$max=0;
for($i=0;$i<10;$i++){
    if($timed)time_sleep_until(max(microtime(true)+0.02,$start+60*$i));
    if(!$closed)$pdo->prepare("INSERT OR REPLACE INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
        ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
    // Exercise fresh native discovery. Set only the due time to isolate this
    // reader from the 28-role background rotation tested in its own suite.
    $state=vp3_specialist_cycle_read_v1($pdo,1,17);
    $state['specialists']['production']['next_review_epoch']=time()-1;
    $pdo->beginTransaction();
    vp3_initiative_owner_lock_v1($pdo,$one);
    vp3_specialist_cycle_write_v1($pdo,$one,17,$state);
    $pdo->commit();
    $changed=microtime(true);
    $due=(int)$start+1800+120*$i;
    $draft->execute([$ids(11+$i),$pid,$sid,$due,time(),time()]);
    $claims=vp3_review_reserve_v2($pdo,$one,$binding,array_diff($roles,['production']));
    $observation=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
    $discovered=microtime(true);
    $scheduled=vp3_initiative_schedule_v1($pdo,$one,17,true,true);
    $plans=scope_runs(1,17,'initiative.plan');
    $run=(int)end($plans)['id'];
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
printf("SPECIALIST_PACE_V8=PASS %s Chat, 10 decisions, %.3fs worst source-to-save, %.3fs total\n",
    $closed?'closed':'open',$max,microtime(true)-$start);
