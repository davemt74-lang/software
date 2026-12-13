<?php
declare(strict_types=1);
require_once __DIR__.'/agent-operator-occurrences-v1.php';
require_once __DIR__.'/user-calendar-v1300.php';
require_once __DIR__.'/phone-recording-pipeline-v1.php';
require_once __DIR__.'/phone-browser-v1.php';
require_once __DIR__.'/agent-operator-question-preparation-v1.php';

/** Detect the typed source using native Calendar metadata without loading private work adapters. */
function vp3_operator_owner_email_occurrence_id_v1(PDO $pdo,array $row): ?string
{
    if((int)($row['contact_id']??-1)!==0)return null;
    $event=user_calendar_event_v1300($pdo,(int)$row['owner_user_id'],(int)$row['event_id']);
    if(!$event||$event['source']!=='agent'||!str_starts_with((string)$event['source_reference'],'operator-owner-email:'))return null;
    return substr($event['source_reference'],strlen('operator-owner-email:'));
}

/** A retained native request identifies this source even after its Calendar entry changes. */
function vp3_operator_github_occurrence_id_v1(PDO $pdo,array $row):?string
{
    if((int)($row['contact_id']??-1)!==0)return null;
    require_once __DIR__.'/agent-github-escalations-schema-v1.php';
    if(vp3_github_escalations_ready_v1($pdo)){
        $q=$pdo->prepare('SELECT id FROM phone_agent_github_call_requests_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?');
        $q->execute([(int)$row['owner_user_id'],(int)$row['event_id'],(int)$row['start_epoch']]);
        $id=$q->fetchColumn();$q->closeCursor();if(is_string($id))return $id;
    }
    $event=user_calendar_event_v1300($pdo,(int)$row['owner_user_id'],(int)$row['event_id']);
    return $event&&$event['source']==='agent'&&str_starts_with((string)$event['source_reference'],'operator-owner-github:')
        ?substr($event['source_reference'],strlen('operator-owner-github:')):null;
}

/** Build an outbound request from current grants. This preview never submits or consumes it. */
function vp3_operator_preview_request_v1(PDO $pdo,array $row,int $now,?array $sourceProof=null):array
{
    if($row['state']!=='prepared')return ['reason'=>'outside_occurrence'];
    $plan=vp3_operator_current_request_v1($pdo,$row,$now,null,$sourceProof);
    if($plan['reason']!=='eligible')return $plan;
    $connection=vp3_phone_twilio_state_v100();
    if(!$connection['configured'])return ['reason'=>'carrier_unavailable'];
    try{
        $answer=vp3_phone_browser_callback_v1('operator_answer',['event'=>'answer']);
        $status=vp3_phone_browser_callback_v1('operator_answer',['event'=>'status']);
    }catch(InvalidArgumentException){return ['reason'=>'carrier_unavailable'];}
    $plan['account_sid']=$connection['account_sid'];
    $plan['fields']+=['Url'=>$answer,'Method'=>'POST','StatusCallback'=>$status,'StatusCallbackMethod'=>'POST'];
    return $plan;
}

/** Revalidate the route and grants for an occurrence whose lifecycle state the caller verified. */
function vp3_operator_current_request_v1(PDO $pdo,array $row,int $now,?string $answeredSid=null,?array $sourceProof=null):array
{
    $owner=(int)$row['owner_user_id'];
    $id=(int)$row['event_id'];
    $end=(int)$row['end_epoch'];
    if($now<(int)$row['start_epoch']||$now>=$end)return ['reason'=>'outside_occurrence'];
    if(vp3_operator_github_occurrence_id_v1($pdo,$row)!==null){
        require_once __DIR__.'/agent-operator-owner-github-v1.php';
        return vp3_operator_owner_github_plan_v1($pdo,$row,$now,$answeredSid,$sourceProof)??['reason'=>'source_changed'];
    }
    require_once __DIR__.'/agent-specialist-native-v1.php';
    try { vp3_specialist_native_job_v1($pdo,['id'=>$owner],'operator',true,'operator-occurrence',$id.':'.(int)$row['start_epoch']); }
    catch (RuntimeException $error) { return ['reason'=>'specialist_unavailable']; }
    $query=$pdo->prepare('SELECT * FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=? AND event_id=?');
    $query->execute([$owner,$id]);
    $assignment=$query->fetch(PDO::FETCH_ASSOC);
    $event=user_calendar_event_v1300($pdo,$owner,$id);
    if(!$assignment||!$assignment['enabled']||(int)$assignment['revision']!==(int)$row['assignment_revision']
        ||!$event||$event['status']!=='active'||!hash_equals($assignment['event_revision'],section12_revision($event))){
        return ['reason'=>'assignment_changed'];
    }
    if($event['source']==='agent'&&str_starts_with((string)$event['source_reference'],'operator-owner-email:')){
        require_once __DIR__.'/agent-operator-owner-email-v1.php';
        return vp3_operator_owner_email_plan_v1($pdo,$row,$now,$answeredSid)??['reason'=>'source_changed'];
    }
    $scope=vp3_phone_workspace_scope_v1($pdo,['id'=>$owner],['conversation_id'=>$assignment['conversation_id'],'agent_id'=>$assignment['chat_agent_id']]);
    $contact=(int)$assignment['contact_id'];
    $policy=vp3_operator_auto_call_row_v1($pdo,$scope,$contact,(int)$assignment['agent_id']);
    if(!$policy||!$policy['enabled'])return ['reason'=>'owner_permission'];
    $bound=vp3_operator_admission_context_v1($pdo,$scope,['contact_id'=>$contact,'number_id'=>(int)$assignment['number_id'],'expected_revision'=>(int)$policy['revision']]);
    $to=$bound['contact']['destination_e164'];
    $line=$bound['line'];
    if(!hash_equals($assignment['destination_hash'],$bound['destination_hash'])
        ||!hash_equals($assignment['line_binding'],hash('sha256',$line['provider_sid'].'|'.$line['phone_e164']))
        ||vp3_operator_admission_policy_block_v1($pdo,$scope,$bound)!=='')return ['reason'=>'route_or_recording_changed'];
    $withdrawn=vp3_operator_recipient_opted_out_v1($pdo,$owner,$bound['destination_hash']);
    if($withdrawn)return ['reason'=>'recipient_opted_out'];
    $mode='scheduled';
    if($event['source']==='agent'&&str_starts_with((string)$event['source_reference'],'operator-outreach:')){
        $mode='spontaneous';
        $q=$pdo->prepare('SELECT a.*,u.missed_event_id,u.purpose FROM phone_operator_outreach_uses_v1 u JOIN phone_operator_agendas_v1 a ON
            a.owner_user_id=u.owner_user_id AND a.contact_id=u.contact_id AND a.revision=u.agenda_revision
            WHERE u.owner_user_id=? AND u.event_id=? AND u.contact_id=? AND a.enabled=1
            AND a.conversation_id=? AND a.chat_agent_id=? AND a.number_id=? AND a.destination_hash=?');
        // The purpose is pinned by the admitted, owner-enabled agenda use.
        // An optional agreement note is not a companion permission or a dial grant.
        $q->execute([$owner,$id,$contact,$scope['conversation_id'],$scope['agent_id'],$line['id'],$bound['destination_hash']]);
        $agenda=$q->fetch(PDO::FETCH_ASSOC);
        if(!$agenda||!isset(VP3_OPERATOR_CALL_PURPOSES_V1[$agenda['purpose']]))return ['reason'=>'agenda_changed'];
        if((int)$agenda['missed_event_id']>0){
            require_once __DIR__.'/agent-operator-outreach-v1.php';
            $reason=vp3_operator_outreach_reason_v1($pdo,$agenda,$agenda['purpose'],$now,$answeredSid);
            if((int)($reason['missed_event_id']??0)!==(int)$agenda['missed_event_id'])return ['reason'=>'agenda_changed'];
        }
        $firstQuestion=strtok($agenda['questions'],"\n");
        $firstTopic=strtok($agenda['topics'],"\n");
        $opening=$firstQuestion?:($firstTopic?'I’m calling about '.$firstTopic.'. Is now a good time to discuss it?':'Is now a good time to follow up on our missed call?');
    }
    // Ordinary outgoing contact calls use the current owner policy plus the
    // exact assigned schedule or enabled agenda. Phone Tracking's separate
    // paired-device route retains its own holder permission checks.
    $seconds=min($end-$now,(int)$policy['max_duration_seconds']);
    if($seconds<=0)return ['reason'=>'outside_occurrence'];
    foreach([$policy] as $settings){
        $settings['max_duration_seconds']=$seconds;
        if(!vp3_operator_admission_window_v1($settings,$now))return ['reason'=>'calling_window'];
        $history=vp3_operator_admission_history_v1($pdo,$scope,$bound,$settings,$now,$answeredSid);
        if(!$history['gap_ok']||!$history['within_limit'])return ['reason'=>'call_frequency'];
    }
    if(!vp3_operator_admission_idle_v1($pdo,$owner,$now,$answeredSid))return ['reason'=>'phone_busy'];
    $calendar=vp3_operator_occurrence_calendar_reason_v1($pdo,$assignment,(int)$row['start_epoch'],$end,$now);
    if($calendar!=='awaiting_dispatch_checks')return ['reason'=>$calendar];
    $plan=['reason'=>'eligible','fields'=>['From'=>$line['phone_e164'],'To'=>$to,'TimeLimit'=>$seconds],
        'objectives'=>$event['description'],'conversation_id'=>(int)$assignment['conversation_id'],
        'agent_id'=>(int)$assignment['agent_id'],'number_id'=>(int)$assignment['number_id'],
        'chat_agent_id'=>(int)$assignment['chat_agent_id'],'contact_id'=>$contact]+($mode==='spontaneous'?['opening'=>$opening]:[]);
    // Question progress changes preparation, never permission, cadence or the number of calls.
    $preparation=vp3_operator_question_preparation_v1($pdo,$scope,$line,$contact,$to,$now);
    if($preparation['state']==='changed')return ['reason'=>'question_preparation_changed'];
    if($preparation['state']==='ready'){
        $missed=$mode==='spontaneous'&&(int)($agenda['missed_event_id']??0)>0;
        if($mode==='spontaneous'&&$answeredSid===null&&$preparation['pending_count']===0&&$preparation['topics']===''&&!$missed)
            return ['reason'=>'questions_reviewed'];
        $plan=array_replace($plan,vp3_operator_question_brief_v1($preparation,$event['description'],$mode==='spontaneous',$missed));
    }
    $plan['contact_call_kind']=$mode==='spontaneous'?'automatic':'scheduled';
    return $plan;
}

function vp3_operator_preview_due_v1(PDO $pdo,int $now):array
{
    $query=$pdo->prepare("SELECT * FROM phone_operator_occurrences_v1 WHERE state='prepared'
        AND start_epoch<=? AND end_epoch>? ORDER BY start_epoch,owner_user_id,event_id LIMIT 100");
    $query->execute([$now,$now]);
    $results=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
        try{
            $preview=section12_owner_transaction($pdo,(int)$row['owner_user_id'],fn()=>vp3_operator_preview_request_v1($pdo,$row,$now));
            $reason=$preview['reason'];
        }catch(VP3PhoneWorkspaceException){$reason='access_changed';}
        $results[$reason]=($results[$reason]??0)+1;
    }
    return $results;
}
