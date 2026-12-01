<?php
declare(strict_types=1);
// Real schedule -> worker -> carrier receipt -> signed answer -> voice turn.
// Dedicated disposable SQLite/MySQL data and injected transports; no live call.
require __DIR__.'/phone-contact-management-v1.php';
require_once dirname(__DIR__).'/includes/agent-operator-dispatch-worker-v1.php';
require_once dirname(__DIR__).'/includes/agent-operator-answer-v1.php';
$baselineChecks=$checks;
vp3_operator_admission_install_v1($pdo);
vp3_operator_auto_call_ensure_schema_v1($pdo);
vp3_phone_recording_ensure_schema_v1($pdo);
ddl("CREATE TABLE phone_voice_turns_v140(id INTEGER PRIMARY KEY AUTOINCREMENT,call_sid VARCHAR(40),step_number INTEGER,owner_user_id INTEGER,agent_id INTEGER,speech_hash TEXT,speech_text TEXT,response_text TEXT,state VARCHAR(16),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(call_sid,step_number))");
vp3_phone_browser_config_save_v1(['api_key_sid'=>'SK'.str_repeat('a',32),'api_key_secret'=>'fixture-secret-for-browser','twiml_app_sid'=>'AP'.str_repeat('b',32)]);
vp3_phone_browser_number_policy_set_v1($pdo,1,true,true);
vp3_phone_recording_save_policy_v1($pdo,user(),7,['enabled'=>true,'retain_audio'=>true,'transcribe'=>true,'analyze'=>false]);
$person=action('save_phone_contact',['contact_id'=>0,'expected_revision'=>'','name'=>'Ordinary telephone contact','phone'=>'+16025550872','relationship'=>'Colleague','notes'=>''])['contact'];
$contact=(int)$person['id'];
c(empty(detail($contact)['connected_phone_id']),'new ordinary contact has no paired phone');
$scope=vp3_phone_workspace_scope_v1($pdo,user(),['agent_id'=>0,'conversation_id'=>11]);
$ownerPermission=['contact_id'=>$contact,'number_id'=>1,'expected_revision'=>0,'expected_destination'=>$person['phone_e164'],
    'expected_line'=>'+16025550101','settings'=>array_replace(vp3_operator_auto_call_defaults_v1(),['window_start'=>'00:00','window_end'=>'23:59']),'enabled'=>true];
vp3_operator_auto_call_save_v1($pdo,$scope,$ownerPermission);
$saved=schedule_save(schedule_input($contact,['mutation_id'=>'unpaired-contact-call-boundary','date'=>gmdate('Y-m-d',time()+3*86400),'time'=>'08:05','recurrence'=>'none','duration_minutes'=>10,'objectives'=>'Discuss the reviewed project update.']))['schedule'];
$assignment=['contact_id'=>$contact,'number_id'=>1,'expected_line'=>'+16025550101','expected_destination'=>$person['phone_e164'],
    'event_id'=>$saved['event_id'],'expected_revision'=>$saved['revision'],'enabled'=>true,'assignment_revision'=>0];
action('assign_scheduled_operator',$assignment);
$q=$pdo->prepare('SELECT next_due_epoch FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=1 AND event_id=?');$q->execute([$saved['event_id']]);$due=(int)$q->fetchColumn();$q->closeCursor();
c(vp3_operator_occurrences_tick_v1($pdo,$due)['prepared']===1,'an unpaired contact prepares when its assigned time arrives');
$q=$pdo->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE owner_user_id=1 AND event_id=?');$q->execute([$saved['event_id']]);$occurrence=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
c(vp3_operator_preview_request_v1($pdo,$occurrence,$due)['reason']==='eligible','no companion or advance recipient-review row is required');
$readiness=vp3_operator_admission_projection_v1($pdo,$scope,vp3_operator_admission_context_v1($pdo,$scope,['contact_id'=>$contact,'number_id'=>1,'expected_revision'=>1]),$due);
$readinessGates=array_column($readiness['gates'],null,'id');
c($readinessGates['recipient_review']['status']==='pass'&&!array_key_exists('holder_modes',$readiness),'contact readiness does not claim or require a connected-holder grant');
$sent=0;$sid='CA'.str_repeat('7',32);$recordSid='RE'.str_repeat('8',32);
$transport=static function(array $plan)use(&$sent,$sid,$person):array{
    ++$sent;c($plan['fields']['To']===$person['phone_e164']&&$plan['fields']['From']==='+16025550101','only the owner-reviewed contact and line reach transport');
    return ['sid'=>$sid,'account_sid'=>vp3_phone_twilio_state_v100()['account_sid'],'from'=>$plan['fields']['From'],'to'=>$plan['fields']['To']];
};
$dispatch=vp3_operator_dispatch_tick_v1($pdo,$transport,$due);
c($dispatch['submitted']===1&&$sent===1,'unpaired ordinary contact reaches the injected carrier once');
c(array_sum(vp3_operator_dispatch_tick_v1($pdo,$transport,$due))===0&&$sent===1,'repeated cron ticks cannot duplicate the call');
$form=['AccountSid'=>vp3_phone_twilio_state_v100()['account_sid'],'CallSid'=>$sid,'From'=>'+16025550101','To'=>$person['phone_e164']];
$callback=static function(string $event,array $extra=[],?callable $generator=null,?callable $recording=null)use($pdo,$form,$due):string{
    $payload=array_replace($form,$extra);$url=vp3_phone_browser_callback_v1('operator_answer',['event'=>$event]);
    return vp3_operator_answer_v1($pdo,$event,$payload,vp3_phone_sms_twilio_signature_v110($url,$payload,'carrier-auth-token-fixture'),$due+1,$generator,$recording);
};
$prompt=$callback('answer');
c(str_contains($prompt,'recorded and transcribed')&&str_contains($prompt,'event=confirm'),'answer reaches the disclosure without a companion profile');
$starts=0;$recording=static function()use(&$starts,$form,$recordSid):array{
    ++$starts;return ['sid'=>$recordSid,'account_sid'=>$form['AccountSid'],'call_sid'=>$form['CallSid'],'source'=>'StartCallRecordingAPI','status'=>'in-progress','channels'=>2];
};
$gather=$callback('confirm',['Digits'=>'1'],null,$recording);
c($starts===1&&str_contains($gather,'event=turn1'),'recording agreement can start the ordinary Agent conversation');
$models=0;$model=static function(string $speech,array $history,array $current)use(&$models,$contact):array{
    ++$models;c($speech==='Hello agent'&&$history===[]&&$current['contact_id']===$contact,'ordinary call receives only its own speech and approved objectives');
    return ['ok'=>true,'answer'=>'Hello. Let us discuss the project update.'];
};
$spoken=$callback('turn1',['SpeechResult'=>'Hello agent'],$model);
c($models===1&&str_contains($spoken,'Let us discuss')&&str_contains($spoken,'event=turn2'),'signed speech callback continues without companion calling preferences');
c($callback('turn1',['SpeechResult'=>'Hello agent'],$model)===$spoken&&$models===1,'carrier replay does not regenerate a reply');
$pdo->exec('UPDATE phone_operator_contact_policies_v1 SET enabled=0');
c($callback('turn2',['SpeechResult'=>'Another update'],$model)===vp3_phone_browser_hangup_v1()&&$models===1,'owner revocation still stops an already submitted call');
c($starts===1,'owner revocation creates no extra recording');

// A prepared occurrence can be retried within its window, and must retain the
// last concrete denial if its window eventually ends without submission.
require_once dirname(__DIR__).'/includes/agent-operator-outcome-chat-v1.php';
$later=schedule_save(schedule_input($contact,['mutation_id'=>'unpaired-contact-dispatch-reason','date'=>gmdate('Y-m-d',time()+4*86400),'time'=>'08:05','recurrence'=>'none','duration_minutes'=>10,'objectives'=>'Review the next update.']))['schedule'];
action('assign_scheduled_operator',array_replace($assignment,['event_id'=>$later['event_id'],'expected_revision'=>$later['revision']]));
$dueQuery=$pdo->prepare('SELECT next_due_epoch FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=1 AND event_id=?');
$dueQuery->execute([$later['event_id']]);$laterDue=(int)$dueQuery->fetchColumn();$dueQuery->closeCursor();
c(vp3_operator_occurrences_tick_v1($pdo,$laterDue)['prepared']===1,'a future assigned occurrence can prepare while owner dialing is off');
$last=static function()use($pdo,$later):array{
    $q=$pdo->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE owner_user_id=1 AND event_id=?');$q->execute([$later['event_id']]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $r;
};
c(vp3_operator_preview_request_v1($pdo,$last(),$laterDue)['reason']==='owner_permission'&&$last()['reason']==='awaiting_dispatch_checks','read-only preview cannot write a dialing observation');
c(vp3_operator_dispatch_tick_v1($pdo,$transport,$laterDue)['skipped']===1&&$sent===1,'an owner denial never reaches the carrier');
c($last()['state']==='prepared'&&$last()['reason']==='owner_permission','a blocked attempt records its real reason without consuming the retryable occurrence');
$pdo->prepare('UPDATE phone_operator_scheduled_assignments_v1 SET conversation_id=21 WHERE owner_user_id=1 AND event_id=?')->execute([$later['event_id']]);
c(vp3_operator_dispatch_tick_v1($pdo,$transport,$laterDue+1)['skipped']===1&&$last()['reason']==='access_changed'&&$sent===1,'an access denial records a bounded reason without exposing a foreign Chat or calling the carrier');
$pdo->prepare('UPDATE phone_operator_scheduled_assignments_v1 SET conversation_id=11 WHERE owner_user_id=1 AND event_id=?')->execute([$later['event_id']]);
$pdo->exec("UPDATE phone_operator_contact_policies_v1 SET enabled=1,window_start='00:01',window_end='00:02'");
c(vp3_operator_dispatch_tick_v1($pdo,$transport,$laterDue+1)['skipped']===1&&$last()['reason']==='calling_window','a newer dialing check replaces the previous denial');
c(vp3_operator_expire_prepared_v1($pdo,$laterDue+600)===1&&$last()['state']==='missed'&&$last()['reason']==='calling_window','expiry preserves the last actual calling-hours blocker');
$outcomes=vp3_operator_outcome_chat_tick_v1($pdo,$laterDue+600);
$message=$pdo->query('SELECT message FROM chat_messages ORDER BY id DESC LIMIT 1')->fetchColumn();
c($outcomes['delivered']===1&&str_contains($message,'Last dialing check:')&&str_contains($message,'saved calling hours'),'the original Chat receives the concrete last dialing blocker with its missed-call outcome');
c(vp3_operator_outcome_chat_tick_v1($pdo,$laterDue+601)['delivered']===0&&$sent===1,'retrying expiry delivery sends no duplicate notification or carrier request');
echo 'PASS '.($checks-$baselineChecks).' ordinary contact call boundary checks ('.($mysql?'MySQL':'SQLite').")\n";
