<?php
declare(strict_types=1);
define('VP3_TASK_CONTROLS_FIXTURE_ONLY_V2',true);
require __DIR__.'/agent-task-controls-v1.php';
require_once dirname(__DIR__).'/includes/agent-working-context-v1.php';
require_once dirname(__DIR__).'/includes/agent-capability-chat-v1.php';
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
function user_agent_get_v236(PDO $pdo,int $owner,int $agent):?array{return $owner===1&&$agent===7?['id'=>7,'is_active'=>1]:null;}
function user_agent_principal_v236(array $user,?array $agent):array{return ['owner_user_id'=>$user['id'],'kind'=>$agent?'user_agent':'system','agent_id'=>$agent['id']??0];}
$checks=0;$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];
$now=new DateTimeImmutable('2026-12-23T07:02:00Z');
$pdo->exec("INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,conversation_id,created_at,updated_at)
    VALUES(81,1,'Payment due','America/Phoenix','2026-12-21 23:58:00','daily','both','2026-12-24T06:58:00Z',10,'',''),
          (82,1,'Payment due','America/Phoenix','2026-12-22 23:58:00','daily','both','2026-12-24T06:58:00Z',10,'','');
    INSERT INTO agent_reminder_occurrences_v1(id,reminder_id,owner_user_id,scheduled_at,wake_at) VALUES
    (91,81,1,'2026-12-22T06:58:00Z','2026-12-23T06:58:00Z'),
    (92,81,1,'2026-12-23T06:58:00Z','2026-12-23T06:58:00Z'),
    (93,82,1,'2026-12-23T06:58:00Z','2026-12-23T06:59:00Z')");
function top_card_v8():array{
    global $pdo,$u,$now;
    $cards=vp3_catch_up_candidates_v1($pdo,$u,'all',7,true,$now);
    $item=$cards['items'][0]??throw new LogicException(json_encode($cards['coverage']));
    return [$item['id'],vp3_working_context_key_v1(1,7,10,$item),$item['reason']];
}
function occurrence_v8(int $oid):array{
    return db()->query("SELECT * FROM agent_reminder_occurrences_v1 WHERE id=$oid")->fetch(PDO::FETCH_ASSOC);
}
reminder_tick_v1($pdo,1,$now);
[$id,$key,$reason]=top_card_v8();
ck($id==='reminder:81'&&str_contains($reason,'Dec 22, 2026')&&str_contains($reason,'MST'),'The card shows the original local date across midnight');
$request=['action'=>'attention_execute','choice'=>'done','source_key'=>$key,'request_id'=>'attention-done-v8'];
$pdo->exec("UPDATE agent_reminder_occurrences_v1 SET wake_at='2026-12-24T06:58:00Z' WHERE id=92");
ck(top_card_v8()[1]!==$key,'Equal wake times and titles cannot identify different original dates');
rejects(fn()=>runControl($request),'A reordered card cannot complete the other date',409);
$pdo->exec("UPDATE agent_reminder_occurrences_v1 SET wake_at='2026-12-23T06:58:00Z' WHERE id=92");
$pdo->exec("CREATE TABLE vp3_main_pending_v2(kind TEXT,source_ref TEXT);
    INSERT INTO vp3_main_pending_v2 SELECT 'reminder',event_ref FROM agent_reminder_delivery_events_v2;
    CREATE TABLE vp3_phone_push_outbox_v1(event_ref TEXT PRIMARY KEY,owner_user_id INTEGER,source_type TEXT,source_id TEXT,
        state TEXT,lease_token TEXT,lease_expires_epoch INTEGER,last_code TEXT,updated_epoch INTEGER);
    INSERT INTO vp3_phone_push_outbox_v1 SELECT event_ref,1,'task_reminder',event_ref,'queued',NULL,0,'',0 FROM agent_reminder_delivery_events_v2;
    INSERT INTO vp3_phone_push_outbox_v1 SELECT 'in-flight',1,'task_reminder',event_ref,'sending','lease',123,'',0
        FROM agent_reminder_delivery_events_v2 WHERE occurrence_id=92;
    UPDATE agent_reminder_occurrences_v1 SET lease_token='claimed',lease_until='2026-12-23T07:03:00Z' WHERE id=92;
    INSERT INTO notifications(user_id,type,source_type,source_id) VALUES(1,'personal_reminder','personal_reminder',92);
    CREATE TRIGGER stop_save BEFORE INSERT ON agent_task_control_requests_v1 BEGIN SELECT RAISE(ABORT,'lost reply'); END");
rejects(fn()=>runControl($request),'Lost final receipt rolls back the complete action');
ck(occurrence_v8(92)['status']==='pending'&&$pdo->query('SELECT COUNT(*) FROM vp3_main_pending_v2')->fetchColumn()==3
    &&$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE state='queued'")->fetchColumn()==3,'Rollback leaves the native item and both outboxes unchanged');
$pdo->exec('DROP TRIGGER stop_save');
$reply=runControl($request);
ck($reply['feedback']['occurrence_id']===92&&$reply['feedback']['scheduled_at']==='2026-12-23T06:58:00Z'
    &&$reply['feedback']['timezone']==='America/Phoenix'&&str_contains($reply['message'],'Dec 22, 2026 at 11:58 PM MST'),
    'The saved answer names the exact item, local time and zone');
ck(occurrence_v8(92)['status']==='done'&&occurrence_v8(91)['status']==='pending'&&occurrence_v8(93)['status']==='pending'
    &&$pdo->query('SELECT next_at FROM agent_reminders_v1 WHERE id=81')->fetchColumn()==='2026-12-24T06:58:00Z',
    'Other overdue dates, a same-title series and tomorrow survive');
require_once dirname(__DIR__).'/includes/agent-initiative-office-records-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-sources-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-diagnostics-v1.php';
$officeScope=['user'=>$u,'principal'=>$p,'conversation_id'=>10,'agent_id'=>7];
$source=['kind'=>'reminder','closed'=>false,'record'=>vp3_initiative_office_reminder_state_v1($pdo,$officeScope,81,true)];
ck(($source['record']['after_completed_occurrence']??false)&&$source['record']['pending_occurrences']===[]
    &&vp3_coordination_task_trigger_v1($source,[],$now)===null
    &&vp3_coordination_task_trigger_v1($source,['followup_question'=>'Is this paid?'],$now)===null
    &&vp3_coordination_task_trigger_v1($source,[],new DateTimeImmutable('2026-12-24T06:59:00Z'))==='overdue',
    'the next daily payment is silent through the planning window and eligible only at its own due time');
$debug=vp3_specialist_reminder_debug_v1($pdo,$u,7,10);
$byDate=array_column($debug['items']??[],null,'occurrence');
ck(($byDate[92]['state']??'')==='done'&&$byDate[92]['series']===81&&$byDate[93]['series']===82
    &&!str_contains(json_encode($debug),'Payment due'),'the scoped trace distinguishes two series without exporting their titles');
ck(occurrence_v8(92)['lease_token']===''&&$pdo->query('SELECT COUNT(*) FROM notifications WHERE source_id=92 AND is_read=1')->fetchColumn()==2
    &&$pdo->query('SELECT COUNT(*) FROM agent_reminder_followup_state_v2 WHERE occurrence_id=92')->fetchColumn()==0
    &&$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE state='cancelled'")->fetchColumn()==1
    &&$pdo->query("SELECT state FROM vp3_phone_push_outbox_v1 WHERE event_ref='in-flight'")->fetchColumn()==='sending'
    &&$pdo->query('SELECT COUNT(*) FROM vp3_main_pending_v2')->fetchColumn()==2,'Done retires outstanding voice, bell, follow-up and queued pushes without rewriting an in-flight attempt');
ck(top_card_v8()[0]==='reminder:82','The other equal-title reminder is still available');
$mid=(int)occurrence_v8(93)['message_id'];
$post=runControl(['action'=>'post_read','message_id'=>$mid]);
$action=['action'=>'post_execute','choice'=>'done_today','message_id'=>$mid,'revision'=>$post['record']['revision'],'request_id'=>'posted-done-v8'];
$result=runControl($action);
ck($result['feedback']['occurrence_id']===93&&occurrence_v8(93)['status']==='done','Done today on a saved post binds independently from the live card');
$pdo->exec('DROP TABLE vp3_main_pending_v2; DROP TABLE vp3_phone_push_outbox_v1');
$path=tempnam(sys_get_temp_dir(),'vp3-return-');
register_shutdown_function(static fn()=>unlink($path));
$pdo->exec('VACUUM INTO '.$pdo->quote($path));
$pdo=new ListTestPDO('sqlite:'.$path);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$pdo->sqliteCreateFunction('NOW',fn()=>gmdate('Y-m-d H:i:s'));
$pdo->sqliteCreateFunction('LAST_INSERT_ID',fn($n)=>$n);
$now=$now->modify('+9 days');
reminder_tick_v1($pdo,1,$now);reminder_tick_v1($pdo,null,$now);
ck(runControl($action)===$result&&runControl($request)===$reply,'After a restart and nine days retries return both original receipts');
rejects(fn()=>runControl(array_replace($action,['request_id'=>'old-again-v8'])),'The expired button cannot affect a subsequent installment',409);
ck(occurrence_v8(92)['status']==='done'&&occurrence_v8(93)['status']==='done'
    &&$pdo->query('SELECT COUNT(*) FROM agent_reminder_delivery_events_v2 WHERE occurrence_id IN (92,93)')->fetchColumn()==2,
    'Open and closed worker passes do not repost either completed occurrence');
$task=runControl(['action'=>'save','kind'=>'task','title'=>'Payment due','request_id'=>'close-native-task',
    'schedule'=>['days'=>1,'timezone'=>'America/Phoenix']])['record'];
$now=new DateTimeImmutable($task['reminder']['next_at']);
reminder_tick_v1($pdo,1,$now);
$rid=(int)$task['reminder']['id'];
$fresh=runControl(['action'=>'read','kind'=>'task','id'=>$task['id']])['record'];
$finished=command('status',$fresh,['status'=>'completed']);
ck($finished['record']['status']==='completed'&&$finished['record']['reminder']['status']==='paused'
    &&$pdo->query("SELECT COUNT(*) FROM agent_reminder_occurrences_v1 WHERE reminder_id=$rid AND status='pending'")->fetchColumn()==0
    &&$pdo->query("SELECT COUNT(*) FROM agent_reminder_followup_state_v2 WHERE reminder_id=$rid")->fetchColumn()==0,
    'Task completion writes the canonical task and closes the linked reminder scope');
// Repeat on the actual local calendar days, including the long gap over New Year.
$schedule=['title'=>'$200 payment due on the 1st and 15th','timezone'=>'America/Phoenix',
    'start_local'=>'2027-01-01T23:59:00','recurrence'=>'monthly','month_days'=>[15,1,15],'delivery'=>'both'];
$now=new DateTimeImmutable('2026-12-31T16:00:00Z');
rejects(fn()=>reminder_schedule_v1(array_replace($schedule,['start_local'=>'2027-01-02T23:59:00']),$now),
    'the first installment must land on the 1st or 15th');
$validated=reminder_schedule_v1($schedule,$now);
ck(reminder_next_v1($validated,new DateTimeImmutable('2027-01-16T06:59:00Z'))==='2027-02-02T06:59:00Z'
    &&reminder_next_v1($validated,new DateTimeImmutable('2028-02-16T06:59:00Z'))==='2028-03-02T06:59:00Z',
    'the 1st and 15th follow the Phoenix calendar across long months and leap years');
$custom=array_replace($schedule,['title'=>'Check orders','start_local'=>'2027-01-04T09:15:00','month_days'=>[28,4,19]]);
$rule=reminder_schedule_v1($custom,$now);
ck(vp3_calendar_public_rule_v1($rule)['month_days']===[4,19,28]&&strlen($rule['recurrence'])<=16
    &&reminder_next_v1($rule,new DateTimeImmutable('2027-01-04T16:15:00Z'))==='2027-01-19T16:15:00Z',
    'arbitrary monthly dates are sorted, stored and scheduled by the same calendar rule');
foreach([[],[0],[4,32],[4,'12'],[4,3.5],null] as $bad)
    rejects(fn()=>reminder_schedule_v1(array_replace($custom,['month_days'=>$bad]),$now),'invalid dates cannot create a monthly series');
$monthEnd=reminder_schedule_v1(['title'=>'Review','timezone'=>'America/Phoenix','start_local'=>'2027-01-31T12:30','recurrence'=>'monthly'],$now);
ck(reminder_next_v1($monthEnd,new DateTimeImmutable('2027-01-31T19:30:00Z'))==='2027-03-31T19:30:00Z',
    'the 31st skips February without slipping into early March');
$dst=reminder_schedule_v1(['title'=>'Inspect','timezone'=>'America/New_York','start_local'=>'2027-02-14T02:30','recurrence'=>'monthly'],$now);
ck(reminder_next_v1($dst,new DateTimeImmutable($dst['next_at']))==='2027-04-14T06:30:00Z',
    'a nonexistent local time is skipped and the original local hour resumes');
$pdo->prepare("INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,conversation_id,created_at,updated_at)
    VALUES(901,1,?,?,?,?,?,?,10,'','')")->execute(array_values($validated));
require_once dirname(__DIR__).'/includes/user-calendar-reminders-v1.php';
$agenda=static fn(array $user,int $agent)=>vp3_calendar_reminder_entries_v1(db(),$user,'2027-01-01 00:00:00','2027-02-01 00:00:00',$agent);
ck(array_column($agenda($u,7),'start_at_utc')===['2027-01-02 06:59:00','2027-01-16 06:59:00']
    &&!$agenda($u,8)&&!$agenda(['id'=>2,'is_active'=>1],7),'Calendar shows both dates only to the correct owner and Agent');
$now=new DateTimeImmutable($validated['next_at']);
reminder_tick_v1($pdo,null,$now);
$installment=$pdo->query("SELECT * FROM agent_reminder_occurrences_v1 WHERE reminder_id=901")->fetch(PDO::FETCH_ASSOC);
$mid=(int)$installment['message_id'];
$card=runControl(['action'=>'post_read','message_id'=>$mid]);
$done=['action'=>'post_execute','choice'=>'done_today','message_id'=>$mid,
    'revision'=>$card['record']['revision'],'request_id'=>'done-first-installment'];
$receipt=runControl($done);
ck(array_column($agenda($u,7),'start_at_utc')===['2027-01-16 06:59:00'],
    'the calendar hides the completed date and keeps the next one');
foreach(['2027-01-02T06:59:00Z','2027-01-03T06:59:00Z','2027-01-16T06:58:59Z'] as $instant){
    $now=new DateTimeImmutable($instant);
    reminder_tick_v1($pdo,1,$now);reminder_tick_v1($pdo,null,$now);
}
$countInstallments=static fn()=>(int)db()->query("SELECT COUNT(*) FROM agent_reminder_delivery_events_v2 WHERE reminder_id=901")->fetchColumn();
ck($countInstallments()===1&&runControl($done)===$receipt&&occurrence_v8((int)$installment['id'])['status']==='done',
    'Done today survives repeated open and closed sweeps without another payment post before the 15th');
$now=new DateTimeImmutable('2027-01-16T06:59:00Z');
reminder_tick_v1($pdo,1,$now);reminder_tick_v1($pdo,null,$now);
ck($countInstallments()===2&&$pdo->query('SELECT next_at FROM agent_reminders_v1 WHERE id=901')->fetchColumn()==='2027-02-02T06:59:00Z',
    'the next installment is delivered once at 11:59 PM Phoenix on the 15th');
$trace=vp3_specialist_reminder_debug_v1($pdo,$u,7,10);
$observed=array_column($trace['items'],null,'series')[901]??[];
ck(($observed['repeat_label']??null)==='Monthly on 1st, 15th'&&($observed['schedule_zone']??null)==='America/Phoenix'
    &&!str_contains(json_encode($trace),'$200'),'the trace identifies the local calendar rule and timezone without sharing the payment text');
echo "SPECIALIST_OCCURRENCES_V8=PASS ($checks checks)\n";
