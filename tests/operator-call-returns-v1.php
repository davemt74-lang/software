<?php
declare(strict_types=1);
if(realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__)require __DIR__.'/phone-contact-management-v1.php';

$peer=detail(1)['contact']['phone_e164'];
$scope=vp3_phone_workspace_scope_v1($pdo,user(),['conversation_id'=>11]);
$lines=vp3_phone_workspace_numbers_v1($pdo,$scope);
function callback_fixture(string $direction,string $state,int $chat=11,int $line=1,int $duration=0):string
{
    global $pdo,$peer;
    $public=bin2hex(random_bytes(16));$agent=$line===1?7:9;$chatAgent=$chat===11?0:7;
    $child=$duration>0?'CA'.bin2hex(random_bytes(16)):null;
    $pdo->prepare("INSERT INTO phone_browser_calls_v1(public_id,owner_user_id,agent_id,phone_number_id,phone_e164,peer_e164,direction,conversation_id,chat_agent_id,state,created_epoch,updated_epoch,ended_epoch,provider_child_sid,duration_seconds) VALUES(?,1,?,?,'+16025550101',?,?,?,?,?,?,?,?,?,?)")
        ->execute([$public,$agent,$line,$peer,$direction,$chat,$chatAgent,$state,time(),time(),time(),$child,$duration]);
    $q=$pdo->prepare('SELECT * FROM phone_browser_calls_v1 WHERE public_id=?');$q->execute([$public]);
    vp3_phone_workspace_delivery_v1($pdo,$q->fetch(),'call','call:'.$public,'Fixture call.');
    return $public;
}
function returns():array{global $pdo,$scope,$lines;return vp3_phone_returns_v1($pdo,$scope,$lines);}
$first=callback_fixture('inbound','no_answer');$second=callback_fixture('inbound','busy');
callback_fixture('outbound','no_answer');callback_fixture('outbound','completed',11,3,12);
$groups=returns();c(count($groups)===1&&$groups[0]['public_id']===$second&&$groups[0]['attempts']===2,'unanswered calls and a return on a different phone line leave the Main Feed group outstanding');
require_once dirname(__DIR__).'/includes/operator-daily-brief-v1.php';
$reader=$pdo;
$secondDevice=new PDO($dsn,$mysql?(getenv('VP3_PHONE_MYSQL_USER')?:'root'):null,$mysql?(getenv('VP3_PHONE_MYSQL_PASSWORD')?:''):null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$brief=vp3_operator_daily_brief_v1($reader,user(),0,11);
c($brief['count']===1 && $brief['items'][0]['attempts']===2 && $brief['items'][0]['message_id']===$groups[0]['anchor'],
    'brief groups two misses, keeps unanswered callbacks outstanding and links the first original card');
$cutoff=$brief['through'];
c(vp3_operator_daily_brief_v1($reader,user(2),0,11)===null,'foreign owner cannot read briefing call details');
$GLOBALS['participant_scope']=['participant_id'=>99];
c(vp3_operator_daily_brief_v1($reader,user(),0,11)===null,'participant cannot project an owner briefing');
unset($GLOBALS['participant_scope']);
vp3_phone_recording_ensure_schema_v1($pdo);
$q=$pdo->prepare('SELECT * FROM phone_browser_calls_v1 WHERE public_id=?');$q->execute([$first]);$missed=$q->fetch();$q->closeCursor();
$vmRef=bin2hex(random_bytes(16));$sid='RE'.bin2hex(random_bytes(16));
$pdo->prepare("INSERT INTO phone_recording_jobs_v1(public_id,owner_user_id,agent_id,phone_number_id,origin_kind,call_id,call_public_id,provider_call_sid,
    provider_account_sid,provider_recording_sid,phone_e164,peer_e164,duration_seconds,policy_json,state,conversation_id,created_epoch,updated_epoch)
    VALUES(?,1,7,1,'browser',?,?,?,?,?,'+16025550101',?,15,?,'ready',11,?,?)")->execute([$vmRef,$missed['id'],$first,'CA'.bin2hex(random_bytes(16)),
    'AC'.str_repeat('a',32),$sid,$peer,'{"purpose":"voicemail"}',time(),time()]);
$jobId=$pdo->lastInsertId();
$vm=vp3_phone_workspace_delivery_v1($pdo,$missed,'voicemail','phone-recording:'.$vmRef,'Fixture voicemail.',
    ['voicemail_offer'=>true,'voicemail_id'=>'job-'.$jobId,'status'=>'ready']);
c(vp3_operator_daily_brief_v1($reader,user(),0,11,$cutoff)['items'][0]['voicemail_message_id']===$vm['message_id'],
    'repeat group retains a voicemail left on its earlier call');
$pdo->prepare('INSERT INTO phone_voicemail_deletions_v1(provider_recording_sid,owner_user_id,provider_account_sid,deleted_epoch,updated_epoch) VALUES(?,1,?,?,?)')->execute([$sid,'AC'.str_repeat('a',32),time(),time()]);
c(vp3_operator_daily_brief_v1($reader,user(),0,11,$cutoff)['items'][0]['voicemail_message_id']===null,'deleted voicemail drops its link while the original call stays outstanding');
$input=schedule_input(1,['return_anchor'=>$groups[0]['anchor'],'date'=>gmdate('Y-m-d',time()+13*86400),'time'=>'03:05','recurrence'=>'none','mutation_id'=>'reviewed-return-schedule-fixture']);
$saved=schedule_save($input)['schedule'];$replay=schedule_save($input);
c(!$replay['created']&&returns()[0]['scheduled_event_id']===$saved['event_id'],'Calendar replay and return list share one saved event');
try{schedule_save(array_replace($input,['mutation_id'=>'second-return-schedule-fixture']));throw new LogicException('Duplicate callback');}catch(RuntimeException $e){c($e->getCode()===409,'another tab cannot schedule the same open callback twice');}
action('cancel_phone_contact_schedule',['contact_id'=>1,'event_id'=>$saved['event_id'],'expected_revision'=>$saved['revision'],'confirmed'=>true]);
c(!isset(returns()[0]['scheduled_event_id']),'cancellation restores the outstanding callback');
$GLOBALS['participant_scope']=['participant_id'=>99];c(returns()===[],'participant cannot read the owner return list');unset($GLOBALS['participant_scope']);
callback_fixture('outbound','completed',11,1,0);c(count(returns())===1,'zero-duration completion has no answer evidence');
$pdo=$secondDevice;
callback_fixture('outbound','completed',12,1,27); // Returning from another Chat resolves the same Main Feed group.
$pdo=$reader;
$cleared=vp3_operator_daily_brief_v1($reader,user(),0,11,$cutoff);
c($cleared['count']===0 && $cleared['items']===[],'device A rereads zero outstanding after device B commits an answered return');
$cards=[];
c(vp3_phone_returns_v1($pdo,$scope,$lines,[$first,$second],$cards)===[]&&count($cards)===2&&$cards[$first]==='returned'&&$cards[$second]==='returned','completed outbound connection closes the matching cards');
$next=callback_fixture('inbound','no_answer');$new=returns()[0];
c($new['public_id']===$next&&$new['attempts']===1&&$new['anchor']!==$input['return_anchor'],'later missed call reopens with a fresh schedule anchor');
c(vp3_operator_daily_brief_v1($reader,user(),0,11,$cutoff)['count']===0,'a new missed call cannot reopen yesterday’s cleared briefing');
callback_fixture('inbound','missed',11,3);
c(vp3_operator_daily_brief_v1($reader,user(),0,11)['count']===2,'the same caller on two assigned lines has two separate callbacks');
for($i=0;$i<51;$i++){
    $peer='+1602555'.str_pad((string)$i,4,'0',STR_PAD_LEFT);
    callback_fixture('inbound','missed');
}
$many=vp3_operator_daily_brief_v1($reader,user(),0,11);
c($many['count']===53 && count($many['items'])===3,'brief reports the full count beyond the Phone list preview limit');
// Two signed-in devices share the canonical callback group and Calendar appointment.
$peer='+16025557891';$one=callback_fixture('inbound','missed');$two=callback_fixture('inbound','missed');
$card=vp3_operator_daily_brief_v1($reader,user(),0,11)['items'][0];
$key=['anchor'=>$card['message_id'],'through'=>$card['through'],'number_id'=>$card['number_id']];
$review=action('brief_callback_review',$key);
c($review['peer']===$peer&&$review['number_id']===1&&$review['agent_id']===7,'review binds an unknown caller to the original assigned line');
$when=['date'=>gmdate('Y-m-d',time()+22*86400),'time'=>'08:15','timezone'=>'America/Phoenix'];
$schedule=action('brief_callback_schedule',$key+$when);
$pdo=$secondDevice;
$fromPhone=vp3_operator_daily_brief_v1($pdo,user(),0,11)['items'][0];
c($fromPhone['scheduled_event_id']===$schedule['event_id']&&$fromPhone['attempts']===2&&$fromPhone['scheduled_at']===$when['date'].'T15:15:00Z',
    'phone sees the desktop appointment in the correct timezone attached to both missed calls');
$again=action('brief_callback_schedule',$key+$when);
c(!$again['created']&&$again['event_id']===$schedule['event_id'],'second device reuses the existing Calendar appointment');
try{action('brief_callback_dismiss',array_replace($key,['number_id'=>3]));throw new LogicException('Wrong line');}
catch(VP3PhoneWorkspaceException $e){c($e->httpStatus===409,'wrong line cannot clear this group');}
$GLOBALS['participant_scope']=['participant_id'=>99];
try{action('brief_callback_dismiss',$key);throw new LogicException('Participant wrote');}
catch(VP3PhoneWorkspaceException $e){c($e->httpStatus===403,'participant cannot clear a private callback');}
unset($GLOBALS['participant_scope']);
$third=callback_fixture('inbound','missed');
action('brief_callback_dismiss',$key);
$pdo=$reader;
$after=vp3_operator_daily_brief_v1($pdo,user(),0,11)['items'][0];
c($after['attempts']===1&&$after['message_id']>$key['through']&&$after['scheduled_event_id']===null,
    'clearing on phone covers the two reviewed misses only; a racing missed call starts a fresh unscheduled group on desktop');
$states=[];vp3_phone_returns_v1($pdo,$scope,$lines,[$one,$two,$third],$states);
c($states[$one]==='dismissed'&&$states[$two]==='dismissed'&&$states[$third]==='outstanding','Phone history distinguishes manual dismissal from an answered return');
try{action('brief_callback_dismiss',$key);throw new LogicException('Stale callback cleared');}
catch(VP3PhoneWorkspaceException $e){c($e->httpStatus===409,'retrying an old clear cannot affect a new missed call');}
$pdo=$secondDevice;callback_fixture('outbound','completed',11,1,19);$pdo=$reader;
$last=vp3_operator_daily_brief_v1($reader,user(),0,11);
c(!in_array($after['message_id'],array_column($last['items'],'message_id'),true)&&$last['count']===53,'answered callback on phone clears the fresh group on desktop');
require_once dirname(__DIR__).'/includes/operator-callback-reminders-v1.php';
function reminder_fixture(string $number,int $days):array{
    global $peer,$pdo;
    $peer=$number;callback_fixture('inbound','missed');callback_fixture('inbound','busy');
    $group=vp3_operator_daily_brief_v1($pdo,user(),0,11)['items'][0];
    $key=['anchor'=>$group['message_id'],'through'=>$group['through'],'number_id'=>1];
    $when=['date'=>gmdate('Y-m-d',time()+$days*86400),'time'=>'12:00','timezone'=>'UTC'];
    $event=action('brief_callback_schedule',$key+$when)['event_id'];
    return [$key,$event,strtotime($when['date'].' 12:00 UTC')];
}
$binding=['owner_user_id'=>1,'agent_id'=>0,'conversation_id'=>11];
[$before,$beforeEvent,$deadline]=reminder_fixture('+16025558001',25);
$pdo=$secondDevice;callback_fixture('outbound','completed',11,1,32);
$pdo=$reader;
vp3_callback_reminder_tick_v1($pdo,$binding,$deadline);
$q=$pdo->prepare('SELECT chat_message_id FROM phone_callback_reminder_receipts_v1 WHERE owner_user_id=1 AND event_id=?');
$q->execute([$beforeEvent]);$seen=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
c($seen&&$seen['chat_message_id']===null,'desktop appointment settled on phone before due produces no Chat card');
c(user_calendar_event_v1300($pdo,1,$beforeEvent)['status']==='active','suppressing a reminder preserves its Calendar entry');
[$open,$event,$deadline]=reminder_fixture('+16025558002',26);
$pdo=$secondDevice;callback_fixture('outbound','no_answer');callback_fixture('outbound','completed',11,1,0);
$pdo=$reader;
c(vp3_callback_reminder_tick_v1($pdo,$binding,$deadline-1)===0,'an outstanding appointment cannot alert early');
c(vp3_callback_reminder_tick_v1($pdo,$binding,$deadline)===1,'an unanswered return produces one due card');
$pdo=$secondDevice;
c(vp3_callback_reminder_tick_v1($pdo,null,$deadline)===0,'the reminder worker and another Chat session share one delivery');
$pdo=$reader;
$q=$pdo->prepare('SELECT m.* FROM phone_callback_reminder_receipts_v1 r JOIN chat_messages m ON m.id=r.chat_message_id WHERE r.event_id=?');
$q->execute([$event]);$message=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();$context=json_decode($message['context_json'],true);
require_once dirname(__DIR__).'/includes/main-feed-push-sources-v2.php';
$pushCaption=static fn(int $when)=>vp3_main_specialist_caption_v2($reader,user(),$binding,$message,$context,$when);
c($pushCaption($deadline-1)===null&&$pushCaption($deadline)==='It’s time to return a call.',
    'Main Feed callback alert requires a currently due return and keeps caller details private');
$projection=static function(PDO $connection,int $now)use($message,$context):?array{
    $history=vp3_callback_reminder_history_v1($connection,user(),0,11,$message,$context,$now);
    return json_decode($history['context_json'],true)['operator_brief']??null;
};
// A transcript from the first of two missed calls must stay attached to its own voicemail.
ddl('CREATE TABLE artist_transcript_sessions_v172(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,metadata_json TEXT,discarded_at DATETIME)');
ddl('CREATE TABLE artist_transcript_segments_v172(id INTEGER PRIMARY KEY,session_id INTEGER,segment_index INTEGER,segment_type VARCHAR(24),transcript_text TEXT)');
$source=$pdo->prepare("SELECT b.* FROM phone_browser_calls_v1 b JOIN phone_browser_deliveries_v1 d
    ON d.owner_user_id=b.owner_user_id AND d.event_key LIKE 'call:%' AND b.public_id=SUBSTR(d.event_key,6)
    WHERE d.owner_user_id=1 AND d.chat_message_id=?");
$source->execute([$open['anchor']]);$original=$source->fetch();$source->closeCursor();
$ref=bin2hex(random_bytes(16));$recordingSid='RE'.bin2hex(random_bytes(16));$callSid='CA'.bin2hex(random_bytes(16));
$pdo->prepare('UPDATE phone_browser_calls_v1 SET provider_call_sid=? WHERE id=?')->execute([$callSid,$original['id']]);
$pdo->prepare("INSERT INTO phone_recording_jobs_v1(public_id,owner_user_id,agent_id,phone_number_id,origin_kind,call_id,call_public_id,
    provider_call_sid,provider_account_sid,provider_recording_sid,phone_e164,peer_e164,duration_seconds,policy_json,state,conversation_id,
    created_epoch,updated_epoch,session_id,transcript_hash) VALUES(?,1,7,1,'browser',?,?,?,?,?,'+16025550101',?,14,?,'ready',11,?,?,321,?)")
    ->execute([$ref,$original['id'],$original['public_id'],$callSid,'AC'.str_repeat('a',32),$recordingSid,$original['peer_e164'],
        '{"purpose":"voicemail"}',time(),time(),str_repeat('a',64)]);
$job=(int)$pdo->lastInsertId();
$meta=['source'=>'phone_call_v1','phone_recording_v1'=>['job_id'=>$job,'call_kind'=>'browser','call_id'=>$original['public_id'],'agent_id'=>7]];
$pdo->prepare('INSERT INTO artist_transcript_sessions_v172 VALUES(321,1,?,NULL)')->execute([json_encode($meta)]);
$request='Can you call me back about Friday’s delivery after two?';
$pdo->prepare("INSERT INTO artist_transcript_segments_v172 VALUES(1,321,0,'transcript',?)")->execute(['Hi there. '.$request.' Thanks.']);
$sourceCard=vp3_phone_workspace_delivery_v1($pdo,$original,'voicemail','phone-recording:'.$ref,'Voicemail.',
    ['voicemail_offer'=>true,'voicemail_id'=>'job-'.$job,'status'=>'ready']);
$quoteCard=$projection($reader,$deadline)['items'][0];
c($quoteCard['voicemail_quote']===$request&&$quoteCard['voicemail_message_id']===$sourceCard['message_id'],'due card quotes the exact request from its linked voicemail on the earlier missed call');
c(!str_contains(json_encode($message),$request),'the saved reminder contains no transcript');
require_once dirname(__DIR__).'/includes/agent-coordination-chat-v1.php';
$model=vp3_coordination_chat_history_v1($reader,user(),0,11,[$message]);
c(!str_contains($model[0]['context_json'],$request),'model history does not receive the display-only quote');
$pdo->prepare('UPDATE artist_transcript_sessions_v172 SET metadata_json=? WHERE id=321')->execute(['{}']);
c(!isset($projection($reader,$deadline)['items'][0]['voicemail_quote']),'a transcript linked to the wrong source cannot supply a quote');
$pdo->prepare('UPDATE artist_transcript_sessions_v172 SET metadata_json=? WHERE id=321')->execute([json_encode($meta)]);
$GLOBALS['deny_transcript']=true;
$redacted=$projection($secondDevice,$deadline)['items'][0];
c(!isset($redacted['voicemail_quote'])&&$redacted['voicemail_message_id']===$sourceCard['message_id'],'permission revocation removes the quote on another device and retains the permitted voicemail link');
unset($GLOBALS['deny_transcript']);
$pdo->exec("UPDATE artist_transcript_segments_v172 SET transcript_text='Just saying hello.' WHERE id=1");
c(!isset($projection($reader,$deadline)['items'][0]['voicemail_quote']),'a greeting alone supplies no request');
$pdo->prepare('UPDATE artist_transcript_segments_v172 SET transcript_text=? WHERE id=1')->execute([$request]);
$pdo->exec('UPDATE artist_transcript_sessions_v172 SET discarded_at=CURRENT_TIMESTAMP WHERE id=321');
c(!isset($projection($reader,$deadline)['items'][0]['voicemail_quote']),'discarded transcript disappears even while its audio survives');
$pdo->exec('UPDATE artist_transcript_sessions_v172 SET discarded_at=NULL WHERE id=321');
$pdo->prepare('INSERT INTO phone_voicemail_deletions_v1(provider_recording_sid,owner_user_id,provider_account_sid,deleted_epoch,updated_epoch) VALUES(?,1,?,?,?)')
    ->execute([$recordingSid,'AC'.str_repeat('a',32),time(),time()]);
$deleted=$projection($secondDevice,$deadline)['items'][0];
c(!isset($deleted['voicemail_quote'])&&$deleted['voicemail_message_id']===null,'deleted voicemail removes both its quote and source link');
$pdo->prepare('DELETE FROM phone_voicemail_deletions_v1 WHERE provider_recording_sid=?')->execute([$recordingSid]); // Restore fixture to exercise a surviving older message.
$card=$projection($reader,$deadline);
c($card['reminder']==='due'&&$card['items'][0]['message_id']===$open['anchor']&&$card['items'][0]['attempts']===2,'due card preserves original history for both misses');
$wrong=vp3_callback_reminder_history_v1($reader,user(2),0,11,$message,$context,$deadline);
c(!isset(json_decode($wrong['context_json'],true)['operator_brief']),'a different owner cannot project reminder details');
$pdo=$secondDevice;
$move=$open+['event_id'=>$event,'scheduled_at'=>$card['items'][0]['scheduled_at'],'date'=>gmdate('Y-m-d',$deadline+86400),'time'=>'13:15','timezone'=>'UTC'];
action('brief_callback_reschedule',$move);
try{action('brief_callback_reschedule',$move);throw new LogicException('Stale time accepted');}
catch(VP3PhoneWorkspaceException $e){c($e->httpStatus===409,'a stale appointment cannot reverse another device’s reschedule');}
$pdo=$reader;
$newDue=strtotime($move['date'].' 13:15 UTC');
c($pushCaption($deadline)===null,'a rescheduled callback cannot push at the old deadline');
c($projection($reader,$deadline)['reminder']==='scheduled'&&$projection($reader,$newDue)['reminder']==='due'
    &&vp3_callback_reminder_tick_v1($reader,null,$newDue)===0,'the original card reflects the new due time without another post');
$pdo=$secondDevice;callback_fixture('outbound','completed',11,1,18);$pdo=$reader;
c($projection($reader,$newDue)===null,'an answered return on the phone removes due actions from the desktop card');
callback_fixture('inbound','missed');
$fresh=vp3_operator_daily_brief_v1($reader,user(),0,11)['items'][0];
c($fresh['attempts']===1&&$fresh['message_id']>$open['through']&&$fresh['scheduled_event_id']===null
    &&$projection($reader,$newDue)===null,'a later miss starts a fresh group and cannot revive the prior appointment');
$freshCard=vp3_operator_daily_brief_v1($reader,user(),0,11,0,$fresh['message_id'],true)['items'][0];
c(!isset($freshCard['voicemail_quote'])&&$freshCard['voicemail_message_id']===null,'later missed group from same caller cannot inherit a surviving older voicemail or quote');
if(!$mysql&&function_exists('pcntl_fork')&&function_exists('stream_socket_pair')){
    [, $raceEvent,$raceDue]=reminder_fixture('+16025558003',28);
    [$parentSocket,$childSocket]=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
    $pid=pcntl_fork();
    if($pid===0){
        fclose($parentSocket);
        $pdo=new PDO($dsn,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        fwrite($childSocket,'R');fread($childSocket,1);
        $delivered=vp3_callback_reminder_tick_v1($pdo,$binding,$raceDue);
        fwrite($childSocket,(string)$delivered);fclose($childSocket);exit(0);
    }
    if($pid<0)throw new RuntimeException('Cannot start competing reminder worker.');
    fclose($childSocket);fread($parentSocket,1);fwrite($parentSocket,'R');
    $delivered=vp3_callback_reminder_tick_v1($reader,null,$raceDue);
    $other=fread($parentSocket,1);fclose($parentSocket);pcntl_waitpid($pid,$status);
    $q=$reader->prepare("SELECT COUNT(*) FROM chat_messages WHERE message='Operator callback reminder.' AND context_json LIKE ?");
    $q->execute(['%"event_id":'.$raceEvent.',%']);
    c(pcntl_wexitstatus($status)===0&&$other!==''&&$delivered+(int)$other===1&&(int)$q->fetchColumn()===1,
        'concurrent cron and Chat workers on independent connections commit exactly one due message');
}
echo "PASS Operator return list and callback scheduling\n";
