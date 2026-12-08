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
callback_fixture('outbound','no_answer');callback_fixture('outbound','completed',12,1,34);callback_fixture('outbound','completed',11,3,12);
$groups=returns();c(count($groups)===1&&$groups[0]['public_id']===$second&&$groups[0]['attempts']===2,'only a confirmed return on the same line and private Chat resolves the group');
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
callback_fixture('outbound','completed',11,1,27);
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
echo "PASS Operator return list and callback scheduling\n";
