<?php
declare(strict_types=1);

// Real native admission, owner authority, SQL transactions, attention and delivery.
// The inherited fixture replaces only external providers; this suite never calls them.
require __DIR__.'/fixtures/profile-attention-pa4b.php';
$checks=0;
function ft_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);++$GLOBALS['checks'];echo "PASS $label\n";}
function ft_reject(callable $run,string $label,?int $status=null):void
{
    try{$run();}catch(VP3ProfileResponseException|VP3ProfileHandoffException|VP3ProfileAttentionException|VP3ProfileAgentPublicException $error){ft_check($status===null||($error->status??$error->httpStatus??null)===$status,$label);return;}
    throw new RuntimeException($label.' unexpectedly succeeded');
}
function ft_settings(int $target,string $mode='user_responses',?int $revision=null):array
{
    return vp3_profile_responses_atomic_v1(db(),fn()=>vp3_profile_response_settings_save_v1(db(),1,$mode,$revision??vp3_profile_response_settings_v1(db(),1,true)['revision'],$target));
}
function ft_new(string $text='When can the owner reply?',int $cid=0):array
{
    pa3_age();$ctx=pa4b_context();$sent=ps_message($text,'agent',$ctx,$cid)['response'];$turn=vp3_profile_handoff_row_pa3(db(),$sent['handoff']['turn_id']);
    $request=$sent['response']['request'];return ['sent'=>$sent,'turn'=>$turn,'ctx'=>$ctx,'request'=>$request,'cid'=>(int)$sent['conversation_id']];
}
function ft_row(int $id):array{$q=db()->prepare('SELECT * FROM profile_agent_owner_requests_v1 WHERE id=?');$q->execute([$id]);return $q->fetch()?:throw new RuntimeException('Missing request.');}
function ft_item(array $case):array{return vp3_profile_response_followthrough_projection_v1(db(),1,$case['request']['id'])??throw new RuntimeException('Missing projection.');}
function ft_receipt(int $id):array{$q=db()->prepare('SELECT context_json FROM profile_agent_messages WHERE id=?');$q->execute([$id]);return json_decode((string)$q->fetchColumn(),true,32,JSON_THROW_ON_ERROR);}
function ft_input(array $case,?int $at=null,array $extra=[]):array
{
    $row=ft_row($case['request']['id']);return array_replace(['owner_request_id'=>(int)$row['id'],'conversation_id'=>(int)$row['conversation_id'],'request_revision'=>(int)$row['revision'],
        'followthrough_revision'=>(int)$row['response_followthrough_revision'],'remind_at_ms'=>$at,'request_id'=>bin2hex(random_bytes(16)),'chat_conversation_id'=>11,'chat_agent_id'=>7],$extra);
}
function ft_attention(array $case):array
{
    $row=ft_row($case['request']['id']);$source=vp3_profile_response_followthrough_source_v1(db(),pa4b_owner(),$row);$q=db()->prepare('SELECT * FROM agent_attention_items WHERE owner_user_id=1 AND source_event_id=?');$q->execute([$source['profile_event_id']]);return $q->fetch()?:throw new RuntimeException('Missing attention.');
}
function ft_presence():void{vp3_profile_handoff_presence_pa3(db(),pa4b_owner(),['tab_id'=>str_repeat('a',32),'chat_conversation_id'=>11,'chat_agent_id'=>7,'visible'=>true,'presence_sequence'=>1]);}
function ft_action(array $case,string $operation='reply'):array
{
    $turn=vp3_profile_handoff_row_pa3(db(),(int)$case['turn']['id']);return vp3_profile_handoff_owner_action_pa3(db(),pa4b_owner(),['operation'=>$operation,'turn_id'=>(int)$turn['id'],'revision'=>(int)$turn['version'],
        'conversation_id'=>(int)$turn['conversation_id'],'chat_conversation_id'=>11,'chat_agent_id'=>7,'request_id'=>bin2hex(random_bytes(16)),'message'=>'Verified owner answer.']);
}

pa4b_reset();
ft_check(vp3_profile_response_followthrough_ready_v1($pdo)&&vp3_profile_response_target_settings_v1($pdo,1)===['ready'=>true,'target_seconds'=>0],'new response target is ready and disabled by default');
vp3_profile_response_followthrough_install_v1($pdo);vp3_profile_response_followthrough_install_v1($pdo);
ft_check(vp3_profile_response_target_settings_v1($pdo,1)['target_seconds']===0,'repeated additive installation keeps the target off');
$pdo->beginTransaction();$error=null;try{vp3_profile_response_followthrough_install_v1($pdo);}catch(RuntimeException $e){$error=$e;}finally{$pdo->rollBack();}
ft_check($error!==null,'installer never implicitly commits an owner transaction');
foreach([-1,1,59,604801,'3600',3600.0,true,null] as $bad)ft_reject(fn()=>vp3_profile_response_target_seconds_v1($bad),'target validation rejects '.get_debug_type($bad).':'.json_encode($bad),422);
$settings=ft_settings(3600);
ft_check($settings['revision']===1&&vp3_profile_response_target_settings_v1($pdo,1)['target_seconds']===3600,'target and response mode save through one canonical revision');
ft_reject(fn()=>ft_settings(60,'automated',0),'stale target settings cannot replace the response policy',409);
ft_check(vp3_profile_response_mode_v1($pdo,1)==='user_responses'&&vp3_profile_response_target_settings_v1($pdo,1)['target_seconds']===3600,'rejected setting preserves both target and User responses');
$pdo->failSql='UPDATE profile_agent_response_settings_v1 SET target_seconds';$error=null;
try{ft_settings(60,'automated');}catch(PDOException $e){$error=$e;}finally{$pdo->failSql='';}
ft_check($error!==null&&vp3_profile_response_mode_v1($pdo,1)==='user_responses'&&vp3_profile_response_settings_v1($pdo,1)['revision']===1,'target write failure rolls the mode and revision back');
vp3_profile_responses_atomic_v1($pdo,fn()=>vp3_profile_response_settings_save_v1($pdo,1,'user_responses',1));
ft_check(vp3_profile_response_target_settings_v1($pdo,1)['target_seconds']===3600,'older setting callers preserve the saved target');

$a=ft_new('First exact question');$row=ft_row($a['request']['id']);$receipt=ft_receipt((int)$row['receipt_message_id']);$target=$receipt['response_target'];
ft_check($target['contract']===VP3_PROFILE_RESPONSE_TARGET_V1&&$target['seconds']===3600&&$target['due_at_ms']===$target['started_at_ms']+3600000,'submission receipt freezes the selected target and exact UTC deadline');
ft_check((int)$row['response_target_due_at_ms']===$target['due_at_ms']&&(int)$row['response_remind_at_ms']===$target['due_at_ms'],'new targeted request schedules its first reminder at its frozen deadline');
ft_settings(0);$b=ft_new('Second exact question',$a['cid']);$off=ft_item($b);
ft_check(ft_item($a)['due_at_ms']===$target['due_at_ms']&&$off['target_seconds']===0&&$off['due_at_ms']===null&&$off['remind_at_ms']===null,'settings change applies only to future cycles; explicit off remains distinguishable');
$before=pa4b_snapshot();$projection=pa4b_readonly(fn()=>vp3_profile_response_followthrough_conversation_v1($pdo,1,$a['cid']));
ft_check(count($projection['items'])===2&&pa4b_snapshot()===$before,'owner timing projections use read-only SQL without changing attention or delivery');
ft_check(vp3_profile_response_followthrough_conversation_v1($pdo,4,$a['cid'])['items']===[],'a foreign owner receives no timing or question excerpts');
$input=ft_input($a,vp3_profile_response_followthrough_now_v1()+7200000);$saved=vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),$input);$changed=ft_row($a['request']['id']);
ft_check(!$saved['duplicate']&&(int)$changed['response_followthrough_revision']===(int)$row['response_followthrough_revision']+1&&(int)$changed['revision']===(int)$row['revision'],'custom reminder changes only its schedule revision');
ft_check((int)$changed['response_target_due_at_ms']===$target['due_at_ms']&&ft_receipt((int)$row['receipt_message_id'])===$receipt&&ft_item($b)['remind_at_ms']===null,'custom reminder leaves the frozen target, immutable receipt, and adjacent question unchanged');
$again=vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),$input);
ft_check($again['duplicate']&&ft_row($a['request']['id'])===$changed,'lost-result retry returns the existing operation without another schedule revision');
ft_reject(fn()=>vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),array_replace($input,['remind_at_ms'=>$input['remind_at_ms']+60000])),'same reminder token cannot target a different instant',409);
ft_reject(fn()=>vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),array_replace($input,['request_id'=>bin2hex(random_bytes(16))])),'another-tab schedule revision cannot be overwritten',409);
foreach([
    ['owner_request_id'=>$b['request']['id']],['conversation_id'=>$a['cid']+999],['chat_conversation_id'=>13,'chat_agent_id'=>9],['chat_agent_id'=>8],['chat_conversation_id'=>0,'chat_agent_id'=>7],['request_revision'=>999],
] as $bad)ft_reject(fn()=>vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),array_replace(ft_input($a,$input['remind_at_ms']),$bad)),'reminder rejects mismatched exact request, owner Chat, Agent or revision');
ft_reject(fn()=>vp3_profile_response_reminder_save_v1($pdo,pa3_owner(4),ft_input($a,$input['remind_at_ms'])),'another owner cannot edit the reminder');
foreach([0,-1,'2000000000000',2000000000000.5,vp3_profile_response_followthrough_now_v1()+10000,vp3_profile_response_followthrough_now_v1()+31*86400000] as $bad)
    ft_reject(fn()=>vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),array_replace(ft_input($a),['remind_at_ms'=>$bad])),'reminder requires a bounded future integer instant',422);
$missing=ft_input($a);unset($missing['remind_at_ms']);ft_reject(fn()=>vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),$missing),'missing instant is not an implicit pause',422);
$paused=vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),ft_input($a));
ft_check(ft_item($a)['remind_at_ms']===null&&ft_item($a)['due_at_ms']===$target['due_at_ms'],'explicit pause cancels reminders while preserving the response target');

// Worker wakes the existing attention generation once, never public inference.
pa4b_reset();ft_settings(60);$a=ft_new();$row=ft_row($a['request']['id']);$due=(int)$row['response_remind_at_ms'];$attention=ft_attention($a);$counts=pp_no_external_snapshot();$events=pa3_count('profile_events');
$pdo->prepare('UPDATE notifications SET is_read=1,read_at=? WHERE user_id=1 AND source_type=? AND source_id=?')->execute(['2026-01-01 00:00:00','profile_event',(int)$attention['source_event_id']]);
ft_check(vp3_profile_response_followthrough_maintenance_v1($pdo,20,1,$due-1)['woken']===0,'worker does not wake a question before the chosen instant');
$woken=vp3_profile_response_followthrough_maintenance_v1($pdo,20,1,$due);$next=ft_attention($a);
ft_check($woken['woken']===1&&(int)$next['wake_generation']===(int)$attention['wake_generation']+1,'deadline reached wakes the existing attention generation once');
$q=$pdo->prepare('SELECT is_read,read_at FROM notifications WHERE user_id=1 AND source_type=? AND source_id=?');$q->execute(['profile_event',(int)$attention['source_event_id']]);$note=$q->fetch();
ft_check((int)$note['is_read']===0&&$note['read_at']===null,'reminder restores unread state on the exact existing notification');
ft_check(vp3_profile_response_followthrough_maintenance_v1($pdo,20,1,$due+1)['woken']===0&&pa3_count('profile_events')===$events&&pp_no_external_snapshot()===$counts,'duplicate worker runs create no extra events, messages, provider work, jobs or inference');
ft_check(ft_item($a)['reminder_fired']&&ft_item($a)['reminder_delivery_needed'],'fired reminder remains discoverable until its native card delivery is recorded');
ft_presence();$d1=pp_delivery($a['turn']);$d2=pp_delivery($a['turn']);$delivered=ft_row($a['request']['id']);
ft_check($d1['chat_message_id']===$d2['chat_message_id']&&(int)$delivered['response_reminder_delivered_revision']===(int)$delivered['response_followthrough_revision']&&$delivered['response_reminder_delivery_id']===$d1['delivery_id'],'reminder delivery records the exact reused native card and generation');
ft_check(!ft_item($a)['reminder_delivery_needed']&&vp3_profile_response_followthrough_due_turns_v1($pdo,1,$due)===[],'confirmed native delivery releases the due-first slot for later questions');
ft_check(pa3_count('chat_messages',"message='Profile attention update.'")===0,'native reminder delivery creates no competing attention Chat message');

// Existing snooze promises are honored; a deliberate custom reminder overrides them.
pa4b_reset();ft_settings(60);$a=ft_new();$row=ft_row($a['request']['id']);$due=(int)$row['response_remind_at_ms'];$attention=ft_attention($a);$later=$due+3600000;
$pdo->prepare("UPDATE agent_attention_items SET status='snoozed',snoozed_until=? WHERE id=?")->execute([gmdate('Y-m-d H:i:s',intdiv($later,1000)),(int)$attention['id']]);
$run=vp3_profile_response_followthrough_maintenance_v1($pdo,20,1,$due);$moved=ft_row($a['request']['id']);
ft_check($run['woken']===0&&(int)$moved['response_remind_at_ms']===intdiv($later,1000)*1000&&(int)$moved['response_target_due_at_ms']===$due,'existing later attention snooze defers only the reminder');
vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),ft_input($a,vp3_profile_response_followthrough_now_v1()+120000));
ft_check(ft_attention($a)['status']==='pending'&&ft_attention($a)['snoozed_until']===null,'explicit owner reminder overrides their previous snooze');

// Lifecycle cancellation and immutable completion evidence use the exact settled set.
pa4b_reset();ft_settings(3600);$a=ft_new('First pending question');$b=ft_new('A later pending question',$a['cid']);$ar=ft_row($a['request']['id']);$br=ft_row($b['request']['id']);$reply=ft_action($a);$evidence=ft_receipt($reply['message_id'])['profile_owner_request_resolution'];
ft_check(ft_row($a['request']['id'])['status']==='answered'&&ft_row($a['request']['id'])['response_remind_at_ms']===null&&ft_row($b['request']['id'])['status']==='waiting','owner reply cancels only requests through the exact replied-to visitor message');
ft_check($evidence['contract']===VP3_PROFILE_OWNER_RESOLUTION_V1&&$evidence['requests']===[['request_id'=>(int)$ar['id'],'receipt_message_id'=>(int)$ar['receipt_message_id'],'submission_revision'=>(int)$ar['revision']]],'actual owner reply freezes its exact request, receipt and submission revision');
ft_settings(0);ft_action($b,'resolve');
ft_check(ft_row($b['request']['id'])['status']==='resolved'&&ft_row($b['request']['id'])['response_remind_at_ms']===null&&ft_receipt($reply['message_id'])['profile_owner_request_resolution']===$evidence,'resolution and future settings do not rewrite prior completion evidence');

pa4b_reset();ft_settings(3600);$a=ft_new();$old=ft_row($a['request']['id']);$oldReceipt=ft_receipt((int)$old['receipt_message_id']);ft_settings(7200,'automated');ft_action($a,'delegate');
ft_check(ft_row($a['request']['id'])['status']==='delegated'&&ft_row($a['request']['id'])['response_remind_at_ms']===null,'explicit delegation cancels the old reminder cycle');
$conversation=vp3_profile_handoff_conversation_pa3($pdo,1,$a['cid']);$resubmitted=vp3_profile_responses_atomic_v1($pdo,fn()=>vp3_profile_owner_request_create_v1($pdo,$a['ctx'],$conversation,(int)$old['visitor_message_id'],'knowledge_gap'));
$reopened=ft_row($a['request']['id']);$newReceipt=ft_receipt((int)$reopened['receipt_message_id']);
ft_check($resubmitted['id']===(int)$old['id']&&(int)$reopened['revision']===(int)$old['revision']+2&&(int)$reopened['response_followthrough_revision']>(int)$old['response_followthrough_revision'],'resubmission reuses the exact request with a fresh lifecycle and schedule generation');
ft_check($newReceipt['response_target']['seconds']===7200&&(int)$reopened['receipt_message_id']!==(int)$old['receipt_message_id']&&ft_receipt((int)$old['receipt_message_id'])===$oldReceipt,'new cycle captures the new target without rewriting the earlier immutable receipt');
ft_reject(fn()=>vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),array_replace(ft_input($a,vp3_profile_response_followthrough_now_v1()+120000),['request_revision'=>(int)$old['revision']])),'previous cycle controls cannot change a resubmitted question',409);

// A malformed/deleted source cannot abort the remaining due batch; SQL failures do.
pa4b_reset();ft_settings(60);$bad=ft_new('Deleted conversation');$good=ft_new('Still available');$when=max((int)ft_row($bad['request']['id'])['response_remind_at_ms'],(int)ft_row($good['request']['id'])['response_remind_at_ms']);
$pdo->prepare('DELETE FROM profile_agent_conversations WHERE id=?')->execute([$bad['cid']]);$result=vp3_profile_response_followthrough_maintenance_v1($pdo,20,1,$when);
ft_check($result['suppressed']===1&&$result['woken']===1&&ft_row($bad['request']['id'])['response_remind_at_ms']===null,'deleted source is suppressed per candidate while later due work proceeds');
$pdo->failSql='SELECT id,owner_user_id,conversation_id,response_followthrough_revision FROM profile_agent_owner_requests_v1';$error=null;try{vp3_profile_response_followthrough_maintenance_v1($pdo,20,1,$when);}catch(PDOException $e){$error=$e;}finally{$pdo->failSql='';}
ft_check($error!==null,'unexpected database failures remain visible to the worker');
pa4b_reset();ft_settings(60);$revoked=ft_new('Revoked after reminder wake');$when=(int)ft_row($revoked['request']['id'])['response_remind_at_ms'];vp3_profile_response_followthrough_maintenance_v1($pdo,20,1,$when);
$pdo->exec("UPDATE users SET password_hash='changed-visitor-credentials' WHERE id=2");$suppressed=vp3_profile_response_followthrough_maintenance_v1($pdo,20,1,$when+1);
ft_check($suppressed['suppressed']===1&&ft_row($revoked['request']['id'])['response_remind_at_ms']===null&&vp3_profile_response_followthrough_due_turns_v1($pdo,1,$when+1)===[],'revoked source after wake is suppressed before native delivery and releases its due slot');

pa4b_reset();ft_settings(3600);$a=ft_new();$before=ft_row($a['request']['id']);$pdo->afterSql=static function(string $sql,PA3PDO $p):void{if(str_starts_with($sql,'INSERT INTO profile_agent_handoff_operations_pa3')){$p->afterSql=null;$p->exec('UPDATE user_profiles SET profile_agent_enabled=0 WHERE user_id=1');}};
ft_reject(fn()=>vp3_profile_response_reminder_save_v1($pdo,pa4b_owner(),ft_input($a,vp3_profile_response_followthrough_now_v1()+120000)),'reminder rechecks current Profile source before committing its saved operation',409);
ft_check(ft_row($a['request']['id'])===$before&&(int)$pdo->query('SELECT profile_agent_enabled FROM user_profiles WHERE user_id=1')->fetchColumn()===1,'source change during save rolls reminder, receipt and transaction effects back together');

// More than one due page, behind twenty newer conversations, must progress by exact delivery.
pa4b_reset();ft_settings(60);$old=[];for($i=0;$i<12;++$i)$old[]=ft_new('Old due question '.$i);ft_settings(0);for($i=0;$i<23;++$i)ft_new('Newer conversation '.$i);
$now=vp3_profile_response_followthrough_now_v1();$ids=array_map(fn($case)=>(int)$case['request']['id'],$old);
$pdo->exec('UPDATE profile_agent_owner_requests_v1 SET response_remind_at_ms='.($now-1000).' WHERE id IN ('.implode(',',$ids).')');ft_presence();
$scope=['chat_conversation_id'=>11,'chat_agent_id'=>7];$first=vp3_profile_handoff_owner_list_pa3($pdo,pa4b_owner(),$scope);$oldTurnIds=array_map(fn($case)=>(int)$case['turn']['id'],$old);$firstDue=array_values(array_intersect(array_column($first['turns'],'turn_id'),$oldTurnIds));
ft_check(count($firstDue)===10&&count($first['turns'])===30,'ten older due conversations appear ahead of twenty newer conversations');
foreach($first['turns'] as $card)pp_delivery(vp3_profile_handoff_row_pa3($pdo,$card['turn_id']));
$second=vp3_profile_handoff_owner_list_pa3($pdo,pa4b_owner(),$scope+['retained_turn_ids'=>$firstDue]);$secondIds=array_column($second['turns'],'turn_id');
ft_check(count(array_intersect($secondIds,$oldTurnIds))===12&&count($second['turns'])===32,'successive poll discovers the remaining due questions while refreshing retained older cards');
foreach($second['turns'] as $card)pp_delivery(vp3_profile_handoff_row_pa3($pdo,$card['turn_id']));
ft_check(vp3_profile_response_followthrough_due_turns_v1($pdo,1)===[],'all due pages drain after native delivery without starving question eleven');
ft_check(pa3_count('chat_messages',"message='Profile visitor conversation.'")===32&&$GLOBALS['pa3ModelCalls']===[]&&$GLOBALS['pa3HomeCalls']===[],'reminder pagination reuses one card per conversation and never authorizes User responses inference');
ft_reject(fn()=>vp3_profile_handoff_owner_list_pa3($pdo,pa4b_owner(),$scope+['retained_turn_ids'=>array_fill(0,21,1)]),'retained-card refresh has a strict bounded input');

// Legacy deployments remain explicitly unknown until upgraded; core owner waits still work.
pa4b_reset();ft_settings(0);$legacy=ft_new();$pdo->exec('ALTER TABLE profile_agent_owner_requests_v1 DROP COLUMN response_reminder_delivery_id');
ft_check(!vp3_profile_response_followthrough_ready_v1($pdo)&&vp3_profile_responses_ready_v1($pdo),'missing reminder migration is separate from core owner-response readiness');
$more=ft_new('Still submitted while reminder upgrade is pending');
ft_check($more['request']['status']==='waiting'&&vp3_profile_response_followthrough_conversation_v1($pdo,1,$more['cid'])['ready']===false&&$GLOBALS['pa3ModelCalls']===[],'missing reminder schema preserves User responses without inference or misleading target coverage');
vp3_profile_response_followthrough_install_v1($pdo);$unknown=ft_item($more);
ft_check($unknown['target_seconds']===null&&$unknown['overdue']===null&&$unknown['due_at_ms']===null,'upgrade leaves legacy target evidence unknown instead of inventing compliance');

echo 'PROFILE_RESPONSE_FOLLOWTHROUGH_V1=PASS '.$checks.' checks '.strtoupper($pdo->getAttribute(PDO::ATTR_DRIVER_NAME))."\n";
