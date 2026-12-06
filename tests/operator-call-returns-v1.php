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
$input=schedule_input(1,['return_anchor'=>$groups[0]['anchor'],'date'=>gmdate('Y-m-d',time()+13*86400),'time'=>'03:05','recurrence'=>'none','mutation_id'=>'reviewed-return-schedule-fixture']);
$saved=schedule_save($input)['schedule'];$replay=schedule_save($input);
c(!$replay['created']&&returns()[0]['scheduled_event_id']===$saved['event_id'],'Calendar replay and return list share one saved event');
try{schedule_save(array_replace($input,['mutation_id'=>'second-return-schedule-fixture']));throw new LogicException('Duplicate callback');}catch(RuntimeException $e){c($e->getCode()===409,'another tab cannot schedule the same open callback twice');}
action('cancel_phone_contact_schedule',['contact_id'=>1,'event_id'=>$saved['event_id'],'expected_revision'=>$saved['revision'],'confirmed'=>true]);
c(!isset(returns()[0]['scheduled_event_id']),'cancellation restores the outstanding callback');
$GLOBALS['participant_scope']=['participant_id'=>99];c(returns()===[],'participant cannot read the owner return list');unset($GLOBALS['participant_scope']);
callback_fixture('outbound','completed',11,1,0);c(count(returns())===1,'zero-duration completion has no answer evidence');
callback_fixture('outbound','completed',11,1,27);$cards=[];
c(vp3_phone_returns_v1($pdo,$scope,$lines,[$first,$second],$cards)===[]&&count($cards)===2&&$cards[$first]==='returned'&&$cards[$second]==='returned','completed outbound connection closes the matching cards');
$next=callback_fixture('inbound','no_answer');$new=returns()[0];
c($new['public_id']===$next&&$new['attempts']===1&&$new['anchor']!==$input['return_anchor'],'later missed call reopens with a fresh schedule anchor');
echo "PASS Operator return list and callback scheduling\n";
