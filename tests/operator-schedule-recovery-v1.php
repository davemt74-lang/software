<?php
declare(strict_types=1);
require __DIR__.'/operator-schedule-save-v1.php';
require_once dirname(__DIR__).'/includes/phone-schedule-recovery-v1.php';
require_once dirname(__DIR__).'/includes/agent-operator-answer-v1.php';
$recoveryChecks=$checks;
foreach(['phone_operator_carrier_attempts_v1','phone_operator_occurrences_v1','phone_operator_scheduled_assignments_v1','phone_browser_calls_v1','phone_voice_calls_v130','user_calendar_events'] as $table)$pdo->exec('DELETE FROM '.$table);
$pdo->exec("UPDATE phone_operator_contact_policies_v1 SET enabled=1,window_start='00:00',window_end='23:59',timezone='UTC'");
$scope=$autoScope;$base=strtotime('tomorrow 12:00 UTC');$now=$base+181;
$sourceInput=array_replace($autoInput,['mutation_id'=>'recovery-original-call-001','objectives'=>'Ask about the project']);
$sourceSave=vp3_phone_contact_schedule_save_v1($pdo,$scope,$sourceInput,$autoNow);
$sourceId=$sourceSave['schedule']['event_id'];
c(vp3_operator_occurrences_tick_v1($pdo,$now)['missed']===1,'the minute worker records a genuinely missed source call');
$sourceBefore=event($sourceId);$ledgerBefore=$pdo->query('SELECT * FROM phone_operator_occurrences_v1')->fetchAll();
$info=static fn(int $at=0):array=>vp3_phone_schedule_recovery_info_v1($pdo,$scope,$id,$sourceId,$base,$at?:$now);
$ready=$info();
c($ready['state']==='ready'&&$ready['event_id']===$sourceId,'missed history exposes a reviewed recovery action');
c($info($base+1)['state']==='blocked','an unfinished original call window cannot be duplicated');
c(!str_contains(json_encode($ready),'provider_sid')&&!str_contains(json_encode($ready),'destination_hash'),'recovery metadata discloses no carrier identifiers or route hashes');
$replacementDue=$base+600;
$input=['agent_id'=>0,'conversation_id'=>11,'contact_id'=>$id,'contact_revision'=>detail($id)['contact']['revision'],'number_id'=>1,
    'source_event_id'=>$sourceId,'source_start_epoch'=>$base,'source_revision'=>$ready['revision'],
    'date'=>gmdate('Y-m-d',$replacementDue),'time'=>gmdate('H:i',$replacementDue),'timezone'=>'UTC','duration_minutes'=>3,'objectives'=>'Ask about the project','confirmed'=>true];
$recover=static fn(array $changes=[]):array=>vp3_phone_schedule_recover_v1($pdo,$scope,array_replace($input,$changes),$now);

// Native read-only preview, including the two local days on opposite sides of midnight.
$previewInput=['agent_id'=>0,'conversation_id'=>11,'contact_id'=>$id,'event_id'=>0,'date'=>'2026-12-03','time'=>'23:36','timezone'=>'America/Phoenix','recurrence'=>'daily','duration_minutes'=>3];
$preview=vp3_phone_schedule_preview_v1($pdo,$scope,$previewInput,strtotime('2026-12-01 UTC'));
c(count($preview['items'])===3&&$preview['items'][0]['start_at']==='2026-12-04T06:36:00+00:00'
    &&str_contains($preview['items'][0]['label'],'Dec 3, 2026, 11:36 PM MST'),'preview keeps Phoenix midnight on the selected local calendar day');
$kir=vp3_phone_schedule_preview_v1($pdo,$scope,array_replace($previewInput,['timezone'=>'Pacific/Kiritimati']),strtotime('2026-12-01 UTC'));
c($kir['items'][0]['start_at']==='2026-12-03T09:36:00+00:00'&&str_contains($kir['items'][0]['label'],'Dec 3'),'opposite UTC offsets use the same reviewed local day');
$dst=vp3_phone_schedule_preview_v1($pdo,$scope,array_replace($previewInput,['date'=>'2027-03-13','time'=>'02:30','timezone'=>'America/New_York']),strtotime('2027-03-01 UTC'));
c(array_column($dst['items'],'start_at')===['2027-03-13T07:30:00+00:00','2027-03-15T06:30:00+00:00','2027-03-16T06:30:00+00:00'],'spring DST preview skips the missing wall time and retains the following local time');
$weekly=vp3_phone_schedule_preview_v1($pdo,$scope,array_replace($previewInput,['date'=>'2027-03-07','time'=>'09:30','timezone'=>'America/New_York','recurrence'=>'weekly']),strtotime('2027-03-01 UTC'));
c(array_column($weekly['items'],'start_at')===['2027-03-07T14:30:00+00:00','2027-03-14T13:30:00+00:00','2027-03-21T13:30:00+00:00'],'weekly preview follows local wall time across DST');
denies(fn()=>vp3_phone_schedule_preview_v1($pdo,$scope,array_replace($previewInput,['date'=>'2027-03-14','time'=>'02:30','timezone'=>'America/New_York']),strtotime('2027-03-01 UTC')),422,'nonexistent local time cannot produce a misleading preview');
denies(fn()=>vp3_phone_schedule_preview_v1($pdo,$scope,array_replace($previewInput,['timezone'=>'Forged/Zone']),strtotime('2026-12-01 UTC')),422,'preview rejects an unknown timezone');
c(event($sourceId)===$sourceBefore&&$pdo->query('SELECT * FROM phone_operator_occurrences_v1')->fetchAll()===$ledgerBefore,'previews leave Calendar and native receipts unchanged');
$httpPreview=api('GET',array_replace($previewInput,['action'=>'phone_contact_schedule_preview','date'=>gmdate('Y-m-d',$base),'time'=>'14:00','timezone'=>'UTC','event_id'=>'0','duration_minutes'=>'3']));
c(count($httpPreview['preview']['items'])===3,'the actual GET boundary parses a numeric duration from query parameters');
denies(fn()=>action('phone_contact_schedule_preview',$previewInput),405,'preview cannot mutate through POST');
denies(fn()=>api('GET',['action'=>'recover_phone_contact_schedule']+$input),405,'recovery requires POST');
denies(fn()=>api('POST',['action'=>'recover_phone_contact_schedule','csrf_token'=>'forged']+$input),403,'recovery requires current CSRF');
denies(fn()=>$recover(['confirmed'=>false]),422,'a replacement needs an explicit reviewed Save');
denies(fn()=>$recover(['source_revision'=>str_repeat('a',64)]),409,'stale source result cannot authorize a replacement');
denies(fn()=>$recover(['source_start_epoch'=>$base-60]),404,'a fabricated occurrence cannot be recovered');
denies(fn()=>$recover(['mutation_id'=>'second-tab-force-new-001']),422,'a client cannot bypass stable per-occurrence idempotency');
denies(fn()=>vp3_phone_schedule_recover_v1($pdo,vp3_phone_workspace_scope_v1($pdo,user(2),['conversation_id'=>21]),array_replace($input,['conversation_id'=>21]),$now),404,'another owner cannot recover this source call');
denies(fn()=>$recover(['conversation_id'=>12,'agent_id'=>7]),404,'another private Chat cannot recover the original receipt');
$GLOBALS['participant_scope']=['participant_id'=>'fixture'];
denies(fn()=>$recover(),403,'a shared participant cannot recover private calls');unset($GLOBALS['participant_scope']);
$pdo->beginTransaction();denies(fn()=>$recover(),409,'recovery cannot inherit a stale consistent snapshot');$pdo->rollBack();
$pdo->exec('UPDATE phone_operator_contact_policies_v1 SET enabled=0');
denies(fn()=>$recover(),409,'current Auto Call revocation blocks recovery');
c((int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===1,'permission failure rolls back the replacement Calendar event');
$pdo->exec('UPDATE phone_operator_contact_policies_v1 SET enabled=1');
$pdo->exec("UPDATE phone_operator_contact_policies_v1 SET window_start='14:00',window_end='15:00'");
denies(fn()=>$recover(),409,'recovery rechecks the replacement time against current calling hours');
$pdo->exec("UPDATE phone_operator_contact_policies_v1 SET window_start='00:00',window_end='23:59'");
$pdo->exec('UPDATE phone_recording_policies_v1 SET enabled=0');
denies(fn()=>$recover(),409,'recording revocation is not bypassed by a recovery action');
$pdo->exec('UPDATE phone_recording_policies_v1 SET enabled=1');
denies(fn()=>$recover(['number_id'=>3]),409,'recovery cannot silently switch the outbound line');
$savedPhone=person($id)['phone'];$pdo->prepare('UPDATE crm_contacts SET phone=? WHERE id=?')->execute(['+16025550666',$id]);
c($info()['state']==='blocked','a changed contact number cannot inherit the missed-call review');
$pdo->prepare('UPDATE crm_contacts SET phone=? WHERE id=?')->execute([$savedPhone,$id]);
$pdo->exec("UPDATE phone_cloud_numbers_v100 SET provider_sid='PNbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' WHERE id=1");
c($info()['state']==='blocked','a changed carrier line cannot inherit the missed-call review');
$pdo->exec("UPDATE phone_cloud_numbers_v100 SET provider_sid='PNaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' WHERE id=1");

$saved=$recover();$replacementId=$saved['schedule']['event_id'];
c($replacementId!==$sourceId&&$saved['schedule']['operator_assignment']==='assigned'&&$saved['schedule']['recurrence']==='none','recovery creates one separate reviewed Operator call');
c(event($sourceId)===$sourceBefore&&$pdo->query('SELECT * FROM phone_operator_occurrences_v1')->fetchAll()===$ledgerBefore,'recovery preserves the original Calendar event and historical receipt byte for byte');
c((int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0,'recovery Save never calls the carrier');
$replay=$recover();
c($replay['schedule']===$saved['schedule']&&!$replay['created']&&(int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===2,'a lost reply or second tab acknowledges the same replacement without rearming it');
denies(fn()=>$recover(['time'=>'12:11']),409,'a second tab cannot change the replacement or create another one');
c($info()['state']==='scheduled'&&$info()['event_id']===$replacementId,'history links to the already saved replacement');
c(vp3_operator_occurrences_tick_v1($pdo,$replacementDue+1)['prepared']===1,'the ordinary worker prepares the replacement without revisiting the original');
$sends=0;$sid='CA'.str_repeat('f',32);
$send=static function(array $plan)use(&$sends,$sid):array{++$sends;return ['sid'=>$sid,'account_sid'=>$plan['account_sid'],'from'=>$plan['fields']['From'],'to'=>$plan['fields']['To']];};
$pdo->exec('UPDATE phone_operator_contact_policies_v1 SET enabled=0');
c(vp3_operator_dispatch_tick_v1($pdo,$send,$replacementDue+1)['submitted']===0&&$sends===0,'revocation after recovery Save still vetoes the call at dispatch');
$pdo->exec('UPDATE phone_operator_contact_policies_v1 SET enabled=1');
c(vp3_operator_dispatch_tick_v1($pdo,$send,$replacementDue+1)['submitted']===1&&$sends===1,'the replacement reaches the injected carrier exactly once');
c(vp3_operator_dispatch_tick_v1($pdo,$send,$replacementDue+2)['submitted']===0&&$sends===1,'repeated worker ticks cannot duplicate the replacement call');
$submitted=vp3_phone_schedule_recovery_info_v1($pdo,$scope,$id,$replacementId,$replacementDue,$replacementDue+9999);
c($submitted['state']==='blocked'&&str_contains($submitted['message'],'finished call result'),'accepted but unfinished calls remain blocked even after the original window ends');
$status=['AccountSid'=>'AC'.str_repeat('a',32),'CallSid'=>$sid,'CallStatus'=>'no-answer'];
$signedUrl=vp3_phone_browser_callback_v1('operator_answer',['event'=>'status']);$signed=$signedUrl;ksort($status);foreach($status as $k=>$v)$signed.=$k.$v;
vp3_operator_answer_v1($pdo,'status',$status,base64_encode(hash_hmac('sha1',$signed,'carrier-auth-token-fixture',true)),$replacementDue+30);
$terminal=vp3_phone_schedule_recovery_info_v1($pdo,$scope,$id,$replacementId,$replacementDue,$replacementDue+31);
c($terminal['state']==='ready','a signed terminal no-answer receipt permits a reviewed retry');
$pdo->exec("UPDATE phone_operator_carrier_attempts_v1 SET state='uncertain' WHERE event_id=".$replacementId);
c(vp3_phone_schedule_recovery_info_v1($pdo,$scope,$id,$replacementId,$replacementDue,$replacementDue+9999)['state']==='blocked','an uncertain transport claim cannot be bypassed using a terminal-looking occurrence');
$pdo->exec("UPDATE phone_operator_carrier_attempts_v1 SET state='submitted' WHERE event_id=".$replacementId);
$pdo->exec("UPDATE phone_operator_occurrences_v1 SET reason='answer_declined' WHERE event_id=".$replacementId);
c(vp3_phone_schedule_recovery_info_v1($pdo,$scope,$id,$replacementId,$replacementDue,$replacementDue+9999)['state']==='blocked','a declined conversation does not expose a retry action');
$pdo->exec("UPDATE phone_operator_occurrences_v1 SET reason='carrier_no_answer' WHERE event_id=".$replacementId);
$destination=hash('sha256',person($id)['phone']);
$pdo->prepare('INSERT INTO phone_operator_recipient_optouts_v1(owner_user_id,destination_hash,withdrawn_epoch) VALUES(?,?,?)')->execute([1,$destination,$now]);
c(vp3_phone_schedule_recovery_info_v1($pdo,$scope,$id,$replacementId,$replacementDue,$replacementDue+9999)['state']==='blocked','current recipient do-not-call overrides an otherwise eligible retry');
$pdo->exec('DELETE FROM phone_operator_recipient_optouts_v1');
$pdo->prepare("UPDATE user_calendar_events SET status='cancelled' WHERE id=?")->execute([$replacementId]);
denies(fn()=>$recover(),409,'canceling a replacement does not permit a stale original request to rearm it');
c((int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===2,'all retries retain a single replacement row');

// Recovering one occurrence must never edit, rearm or shift an entire repeating series.
$repeatDue=$base+2*86400+7200;$repeatNow=$repeatDue+181;
$repeatSave=vp3_phone_contact_schedule_save_v1($pdo,$scope,array_replace($sourceInput,[
    'mutation_id'=>'recovery-recurring-source-001','date'=>gmdate('Y-m-d',$repeatDue),'time'=>'14:00','recurrence'=>'daily']),$autoNow);
$repeatId=$repeatSave['schedule']['event_id'];
c(vp3_operator_occurrences_tick_v1($pdo,$repeatNow)['missed']===1,'the ordinary worker retains a missed occurrence of a daily series');
$repeatBefore=event($repeatId);$assignmentBefore=$pdo->query('SELECT * FROM phone_operator_scheduled_assignments_v1 WHERE event_id='.$repeatId)->fetch();
$repeatReady=vp3_phone_schedule_recovery_info_v1($pdo,$scope,$id,$repeatId,$repeatDue,$repeatNow);
$one=vp3_phone_schedule_recover_v1($pdo,$scope,array_replace($input,[
    'source_event_id'=>$repeatId,'source_start_epoch'=>$repeatDue,'source_revision'=>$repeatReady['revision'],
    'date'=>gmdate('Y-m-d',$repeatDue),'time'=>'14:20']),$repeatNow);
c($one['schedule']['recurrence']==='none'&&event($repeatId)===$repeatBefore
    &&$pdo->query('SELECT * FROM phone_operator_scheduled_assignments_v1 WHERE event_id='.$repeatId)->fetch()===$assignmentBefore,'one recovery leaves the repeating series and its next due time unchanged');
$conflictTime=gmdate('Y-m-d',$repeatDue+86400);
denies(fn()=>vp3_phone_contact_schedule_save_v1($pdo,$scope,array_replace($sourceInput,[
    'mutation_id'=>'recovery-conflict-fixture-001','date'=>$conflictTime,'time'=>'14:00']),$repeatNow),409,'recovery continues to use canonical Calendar conflicts');
echo 'PASS '.($checks-$recoveryChecks).' scheduled call recovery and timezone preview checks ('.($mysql?'MySQL':'SQLite').")\n";
