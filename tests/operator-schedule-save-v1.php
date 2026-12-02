<?php
declare(strict_types=1);
// Exercise the actual Save -> native assignment -> worker -> fake carrier path.
// Use the native SQLite/MySQL contact fixture, without SQLite-only handset tests.
require __DIR__.'/phone-contact-management-v1.php';
require_once dirname(__DIR__).'/includes/agent-operator-dispatch-worker-v1.php';
vp3_operator_admission_install_v1($pdo);
vp3_operator_auto_call_ensure_schema_v1($pdo);
vp3_phone_recording_ensure_schema_v1($pdo);
ddl("CREATE TABLE phone_voice_turns_v140(id INTEGER PRIMARY KEY AUTOINCREMENT,call_sid VARCHAR(40),step_number INTEGER,owner_user_id INTEGER,agent_id INTEGER,speech_hash TEXT,speech_text TEXT,response_text TEXT,state VARCHAR(16),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(call_sid,step_number))");
vp3_phone_browser_config_save_v1(['api_key_sid'=>'SK'.str_repeat('a',32),'api_key_secret'=>'fixture-secret-for-browser','twiml_app_sid'=>'AP'.str_repeat('b',32)]);
vp3_phone_browser_number_policy_set_v1($pdo,1,true,true);
vp3_phone_recording_save_policy_v1($pdo,user(),7,['enabled'=>true,'retain_audio'=>true,'transcribe'=>true,'analyze'=>false]);
$pdo->exec('DELETE FROM phone_operator_scheduled_assignments_v1');
$pdo->exec('DELETE FROM phone_operator_occurrences_v1');
$pdo->exec('DELETE FROM phone_operator_carrier_attempts_v1');
$pdo->exec('DELETE FROM phone_browser_calls_v1');
$pdo->exec('DELETE FROM phone_voice_calls_v130');
$pdo->exec('DELETE FROM user_calendar_events');
$autoScope=vp3_phone_workspace_scope_v1($pdo,user(),['conversation_id'=>11,'agent_id'=>0]);
$autoPerson=detail($id)['contact'];
vp3_operator_auto_call_save_v1($pdo,$autoScope,['contact_id'=>$id,'number_id'=>1,'expected_revision'=>0,
    'expected_destination'=>$autoPerson['phone_e164'],'expected_line'=>'+16025550101',
    'settings'=>vp3_operator_auto_call_defaults_v1(),'enabled'=>true]);
$autoNow=time();$autoDue=strtotime('tomorrow 12:00:00 UTC');
$autoInput=schedule_input($id,['mutation_id'=>'fixture-atomic-operator-save-001','date'=>gmdate('Y-m-d',$autoDue),
    'agent_id'=>0,'conversation_id'=>11,
    'time'=>gmdate('H:i',$autoDue),'timezone'=>'UTC','recurrence'=>'none','duration_minutes'=>3,'objectives'=>'',
    'operator_call'=>true,'assignment_revision'=>0]);
$pdo->exec('UPDATE phone_operator_contact_policies_v1 SET enabled=0');
denies(fn()=>vp3_phone_contact_schedule_save_v1($pdo,$autoScope,$autoInput,$autoNow),409,'an Operator Save explains missing contact calling permission');
c((int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===0,'missing permission cannot leave a misleading Calendar-only save');
$pdo->exec("UPDATE phone_operator_contact_policies_v1 SET enabled=1,window_start='13:00',window_end='14:00',timezone='UTC'");
denies(fn()=>vp3_phone_contact_schedule_save_v1($pdo,$autoScope,$autoInput,$autoNow),409,'a call outside the saved calling hours fails before saving');
c((int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===0,'calling-hours failure rolls back the Calendar and assignment together');
$pdo->exec("UPDATE phone_operator_contact_policies_v1 SET enabled=1,window_start='00:00',window_end='23:59',timezone='UTC'");
$autoSave=vp3_phone_contact_schedule_save_v1($pdo,$autoScope,$autoInput,$autoNow);
$autoEvent=$autoSave['schedule']['event_id'];
$autoAssignment=$pdo->query('SELECT * FROM phone_operator_scheduled_assignments_v1')->fetch(PDO::FETCH_ASSOC);
c($autoSave['schedule']['operator_assignment']==='assigned'&&(int)$autoAssignment['enabled']===1
    &&(int)$autoAssignment['next_due_epoch']===$autoDue,'one Save stores both the Calendar event and its exact Operator assignment');
c($autoSave['schedule']['objectives']==='Check in and ask how things are going.','blank notes have the disclosed general check-in objective');
c((int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0,'saving the setting cannot submit a carrier call');
$autoReplay=vp3_phone_contact_schedule_save_v1($pdo,$autoScope,$autoInput,$autoNow);
c($autoReplay['schedule']===$autoSave['schedule']&&!$autoReplay['created']
    &&(int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===1
    &&(int)$pdo->query('SELECT revision FROM phone_operator_scheduled_assignments_v1')->fetchColumn()===1,'a lost-response create retry acknowledges the same assignment without changing its revision');
denies(fn()=>vp3_phone_contact_schedule_save_v1($pdo,$autoScope,array_replace($autoInput,['operator_call'=>false]),$autoNow),409,'a changed setting cannot reuse the original create receipt');
$autoEdit=array_replace($autoInput,['event_id'=>$autoEvent,'expected_revision'=>$autoSave['schedule']['revision'],
    'objectives'=>'Changed without reviewing the assignment','assignment_revision'=>0]);
denies(fn()=>vp3_phone_contact_schedule_save_v1($pdo,$autoScope,$autoEdit,$autoNow),409,'stale assignment review rejects an edit');
c(event($autoEvent)['description']===$autoSave['schedule']['objectives'],'assignment failure rolls the Calendar edit back atomically');
$noChat=vp3_phone_workspace_scope_v1($pdo,user(),['agent_id'=>0]);
denies(fn()=>vp3_phone_contact_schedule_save_v1($pdo,$noChat,array_replace($autoInput,[
    'conversation_id'=>0,'mutation_id'=>'fixture-atomic-no-private-chat','time'=>gmdate('H:i',$autoDue+600)]),$autoNow),409,'Operator saves require a private Chat');
c((int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===1,'missing Chat leaves no half-saved Calendar reminder');
$pdo->exec("UPDATE phone_operator_contact_policies_v1 SET enabled=1,window_start='00:00',window_end='23:59',timezone='UTC'");
c(vp3_operator_occurrences_tick_v1($pdo,$autoDue+1)['prepared']===1,'the ordinary minute worker discovers the assignment saved by the form');
$autoSends=0;
$autoDispatch=vp3_operator_dispatch_tick_v1($pdo,static function(array $plan)use(&$autoSends):array{
    ++$autoSends;
    return ['sid'=>'CA'.str_repeat('e',32),'account_sid'=>$plan['account_sid'],'from'=>$plan['fields']['From'],'to'=>$plan['fields']['To']];
},$autoDue+1);
c($autoDispatch['submitted']===1&&$autoSends===1,'the saved call reaches the injected carrier boundary exactly once');
c(vp3_operator_dispatch_tick_v1($pdo,static fn()=>throw new RuntimeException('Duplicate carrier call'),$autoDue+2)['submitted']===0,'repeated minute ticks cannot resubmit the saved call');
$receipts=vp3_operator_schedule_receipts_v1($pdo,$autoScope);
c($receipts['coverage']==='ready'&&$receipts['items'][0]['reason']==='carrier_submitted','Phone state and ddd can read the exact latest saved carrier outcome');
$otherChat=vp3_phone_workspace_scope_v1($pdo,user(),['conversation_id'=>12,'agent_id'=>7]);
c(vp3_operator_schedule_receipts_v1($pdo,$otherChat)['items']===[],'another private Chat cannot read the receipt');
$autoOff=array_replace($autoInput,['event_id'=>$autoEvent,'expected_revision'=>section12_revision(event($autoEvent)),
    'assignment_revision'=>1,'operator_call'=>false,'date'=>gmdate('Y-m-d',$autoDue+600),'time'=>gmdate('H:i',$autoDue+600)]);
vp3_phone_contact_schedule_save_v1($pdo,$autoScope,$autoOff,$autoNow);
c((int)$pdo->query('SELECT enabled FROM phone_operator_scheduled_assignments_v1')->fetchColumn()===0
    &&vp3_operator_schedule_receipts_v1($pdo,$autoScope)['items'][0]['reason']==='carrier_submitted','turning Operator off preserves the historical carrier receipt');
$reminder=vp3_phone_contact_schedule_save_v1($pdo,$autoScope,array_replace($autoInput,[
    'mutation_id'=>'fixture-expired-calendar-reminder','operator_call'=>false,'time'=>gmdate('H:i',$autoDue+1200)]),$autoNow);
$book=vp3_phone_contact_schedule_book_v1($pdo,$autoScope,$id,$autoDue+1500);
$reminderRows=array_values(array_filter($book['history'],static fn(array $row):bool=>(int)$row['event_id']===$reminder['schedule']['event_id']));
c(count($reminderRows)===1&&$reminderRows[0]['reason']==='operator_not_assigned'&&$reminderRows[0]['observed_epoch']===0,
    'an expired unassigned reminder remains visible without inventing a worker or carrier result');
$plain=vp3_phone_contact_schedule_save_v1($pdo,$noChat,array_replace($autoInput,[
    'conversation_id'=>0,'mutation_id'=>'fixture-reminder-without-chat','operator_call'=>false,'time'=>gmdate('H:i',$autoDue+1800)]),$autoNow);
c($plain['schedule']['operator_assignment']==='off'
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_scheduled_assignments_v1')->fetchColumn()===1,
    'an explicit Calendar-only reminder still works outside a private Chat without creating call authority');
echo "PASS atomic Operator schedule Save, replay, worker dispatch and retained history\n";
