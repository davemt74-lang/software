<?php
declare(strict_types=1);

require_once __DIR__.'/profile-response-analytics-data-v1.php';
require_once dirname(__DIR__,2).'/includes/profile-browser-phone-schema-v1.php';
require_once dirname(__DIR__,2).'/includes/profile-browser-voice-schema-v1.php';

function profile_voice_reporting_context_v1(PDO $pdo,int $id,callable $change): void
{
    $q=$pdo->prepare('SELECT context_json FROM profile_agent_messages WHERE id=?');$q->execute([$id]);$raw=$q->fetchColumn();
    if($raw===false)throw new RuntimeException('Missing exact fixture message.');$value=$raw===null||$raw===''?[]:json_decode((string)$raw,true,64,JSON_THROW_ON_ERROR);
    $pdo->prepare('UPDATE profile_agent_messages SET context_json=? WHERE id=?')->execute([json_encode($change($value),JSON_THROW_ON_ERROR),$id]);
}
function profile_voice_reporting_target_v1(PDO $pdo,array $request,int $seconds,?int $replyAt=null): void
{
    $start=$request['created_at_ms'];$target=['contract'=>'vp3.profile-response-target.v1','seconds'=>$seconds,'started_at_ms'=>$start,'due_at_ms'=>$seconds>0?$start+$seconds*1000:null];
    profile_voice_reporting_context_v1($pdo,$request['receipt_message_id'],static fn(array $context):array=>$context+['response_target'=>$target]);
    $pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_target_seconds=?,response_target_due_at_ms=?,response_wait_started_at_ms=?,response_remind_at_ms=?,response_followthrough_revision=1 WHERE id=?')
        ->execute([$seconds,$target['due_at_ms'],$start,$replyAt===null?$target['due_at_ms']:null,$request['id']]);
    if($replyAt!==null)profile_voice_reporting_context_v1($pdo,$request['reply_message_id'],static fn(array $context):array=>$context+[
        'profile_owner_request_resolution'=>['contract'=>'vp3.profile-owner-resolution.v1','answered_at_ms'=>$replyAt,'requests'=>[
            ['request_id'=>$request['id'],'receipt_message_id'=>$request['receipt_message_id'],'submission_revision'=>1]]]]);
}
function profile_voice_reporting_call_v1(PDO $pdo,array $request,int $number,int $at,string $route,string $state,int $seconds,array $kinds): array
{
    $q=$pdo->prepare('SELECT * FROM profile_agent_conversations WHERE id=?');$q->execute([$request['conversation_id']]);$conversation=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare("SELECT context_json FROM profile_agent_messages WHERE conversation_id=? AND sender_type='system'");$q->execute([$request['conversation_id']]);$binding=json_decode($q->fetchColumn(),true,64,JSON_THROW_ON_ERROR);
    $q=$pdo->prepare('SELECT session_key FROM profile_visit_sessions WHERE id=?');$q->execute([(int)$conversation['profile_session_id']]);$session=(string)$q->fetchColumn();
    $id=substr(hash('sha256','voice-report-call-'.$number),0,32);$mid=max(1380000+$number,(int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM profile_agent_messages')->fetchColumn()+10);
    $call=['public_id'=>$id,'owner_user_id'=>1,'profile_agent_id'=>(int)$conversation['profile_agent_id'],'phone_agent_id'=>7,'phone_number_id'=>1,'phone_e164'=>'+14155550111','phone_revision'=>1,
        'profile_session_id'=>(int)$conversation['profile_session_id'],'visitor_user_id'=>(int)$conversation['visitor_user_id'],'conversation_id'=>(int)$conversation['id'],
        'credential_hash'=>$binding['credential_hash'],'visitor_auth_revision'=>hash('sha256','fixture'),'session_fingerprint'=>hash('sha256',$session),'client_request_id'=>$id,
        'identity'=>'vp3_profile_'.$id,'intent_hash'=>hash('sha256','intent'.$id),'config_fingerprint'=>hash('sha256','config'),'state'=>$state,'route_kind'=>$route,
        'provider_account_sid'=>'AC'.str_repeat('1',32),'provider_call_sid'=>'CA'.$id,'response_twiml'=>'PRIVATE_PROVIDER_TWIML','duration_seconds'=>$seconds,
        'created_ms'=>$at,'expires_ms'=>$at+90000,'updated_ms'=>$at+60000,'ended_ms'=>$state==='prepared'?null:$at+60000,'receipt_message_id'=>$mid];
    profile_analytics_period_fixture_row_v1($pdo,'profile_agent_messages',['id'=>$mid,'conversation_id'=>$request['conversation_id'],'sender_type'=>'receipt','sender_user_id'=>null,'message'=>'Browser phone call requested.',
        'context_json'=>json_encode(['contract'=>'vp3.profile-browser-phone.v1','call_id'=>$id],JSON_THROW_ON_ERROR),'created_at'=>gmdate('Y-m-d H:i:s',intdiv($at,1000))]);
    profile_analytics_period_fixture_row_v1($pdo,'profile_browser_phone_calls_v1',$call,'public_id');
    $pdo->prepare('DELETE FROM profile_browser_phone_events_v1 WHERE call_id=?')->execute([$id]);
    foreach($kinds as $index=>$kind){$eventRoute=match($kind){'prepared'=>'pending','owner_ringing','owner_answered'=>'owner','agent_routed'=>'agent','voicemail_routed'=>'voicemail',default=>$route};
        $eventState=match($kind){'prepared'=>'prepared','owner_ringing'=>'ringing','terminal'=>$state,default=>'answered'};
        $pdo->prepare('INSERT INTO profile_browser_phone_events_v1(call_id,event_key,owner_user_id,conversation_id,event_kind,call_state,route_kind,duration_seconds,recorded_at_ms) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([$id,$kind,1,$request['conversation_id'],$kind,$eventState,$eventRoute,$kind==='terminal'?$seconds:0,$at+$index*1000]);
    }
    return $call;
}
function profile_voice_reporting_spoken_v1(PDO $pdo,array $request,array $call,bool $answer): void
{
    $marker=['contract'=>'vp3.profile-browser-voice.v1','call_id'=>$call['public_id'],'step_number'=>1];
    profile_voice_reporting_context_v1($pdo,$request['visitor_message_id'],static fn(array $context):array=>$context+['profile_voice'=>$marker]);
    $q=$pdo->prepare('SELECT message FROM profile_agent_messages WHERE id=?');$q->execute([$request['visitor_message_id']]);$speech=(string)$q->fetchColumn();$answerId=$answer?$request['visitor_message_id']+2:null;
    if($answer){
        profile_analytics_period_fixture_row_v1($pdo,'profile_agent_messages',['id'=>$answerId,'conversation_id'=>$request['conversation_id'],'sender_type'=>'agent','sender_user_id'=>null,
            'message'=>'Aurora consultations are available on Tuesdays.','context_json'=>json_encode(['profile_voice'=>$marker,'visitor_message_id'=>$request['visitor_message_id'],'handoff_turn_id'=>$request['turn_id'],
                'profile_handoff'=>['contract'=>'vp3.profile-handoff.v1','turn_id'=>$request['turn_id'],'visitor_message_id'=>$request['visitor_message_id']]],JSON_THROW_ON_ERROR),
            'created_at'=>gmdate('Y-m-d H:i:s',intdiv($call['created_ms']+3000,1000))]);
        $pdo->prepare("UPDATE profile_agent_handoff_turns_pa3 SET state='replied',answer_message_id=? WHERE id=?")->execute([$answerId,$request['turn_id']]);
        $pdo->prepare('DELETE FROM profile_agent_owner_requests_v1 WHERE id=?')->execute([$request['id']]);
        $pdo->prepare('DELETE FROM profile_agent_messages WHERE id=?')->execute([$request['receipt_message_id']]);
    }
    profile_analytics_period_fixture_row_v1($pdo,'profile_browser_voice_turns_v1',['call_id'=>$call['public_id'],'step_number'=>1,'owner_user_id'=>1,'profile_agent_id'=>$call['profile_agent_id'],
        'conversation_id'=>$request['conversation_id'],'visitor_message_id'=>$request['visitor_message_id'],'answer_message_id'=>$answerId,'owner_request_id'=>$answer?null:$request['id'],
        'handoff_turn_id'=>$request['turn_id'],'speech_hash'=>hash('sha256',$speech),'state'=>$answer?'answered':'submitted','source_dependencies_json'=>'[]','response_policy_revision'=>1,
        'response_token'=>str_repeat('f',32),'created_at_ms'=>$call['created_ms']+2000,'completed_at_ms'=>$call['created_ms']+3000],'call_id');
}
function profile_voice_reporting_fixture_v1(PDO $pdo,array $fixture,DateTimeImmutable $now): array
{
    vp3_profile_responses_install_v1($pdo);vp3_profile_response_followthrough_install_v1($pdo);vp3_profile_browser_phone_install_v1($pdo);vp3_profile_browser_voice_install_v1($pdo);
    $at=($fixture['cutoff']-86400+28800)*1000;$live=$now->getTimestamp()*1000;$requests=[];
    foreach(['on_time'=>[101,$at,3600,$at+3600000],'late'=>[102,$at+60000,600,$at+661000],'off'=>[103,$at+120000,0,$at+180000],
        'previous'=>[104,$at-86400000,1200,$at-86340000],'waiting'=>[105,$live-7200000,3600,null],'waiting_off'=>[106,$live-600000,0,null],
        'spoken_waiting'=>[107,$at+300000,3600,null],'spoken_answer'=>[108,$at+420000,0,null]] as $name=>[$number,$created,$seconds,$reply]){
        $request=profile_response_analytics_request_fixture_v1($pdo,$fixture,$number,'Aurora '.$name.' question?','knowledge_gap',$created,$reply===null?'waiting':'answered',$reply);
        profile_voice_reporting_target_v1($pdo,$request,$seconds,$reply);$requests[$name]=$request;
    }
    $calls=[];
    $calls['owner']=profile_voice_reporting_call_v1($pdo,$requests['on_time'],1,$at,'owner','completed',45,['prepared','connected','owner_ringing','owner_answered','terminal']);
    $calls['agent']=profile_voice_reporting_call_v1($pdo,$requests['spoken_answer'],2,$at+420000,'agent','completed',25,['prepared','connected','agent_routed','terminal']);
    $calls['voicemail']=profile_voice_reporting_call_v1($pdo,$requests['spoken_waiting'],3,$at+300000,'voicemail','busy',0,['prepared','voicemail_routed','terminal']);
    $calls['previous']=profile_voice_reporting_call_v1($pdo,$requests['previous'],4,$at-86400000,'pending','failed',0,['prepared','terminal']);
    profile_voice_reporting_spoken_v1($pdo,$requests['spoken_answer'],$calls['agent'],true);profile_voice_reporting_spoken_v1($pdo,$requests['spoken_waiting'],$calls['voicemail'],false);
    return ['requests'=>$requests,'calls'=>$calls];
}
