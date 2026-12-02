<?php
declare(strict_types=1);

require_once __DIR__.'/phone-contact-schedules-v1.php';
require_once __DIR__.'/agent-operator-admission-v1.php';

/** Read-only projection. Preview and Save use the same Calendar parser and recurrence. */
function vp3_phone_schedule_preview_v1(PDO $pdo,array $scope,array $input,int $now): array
{
    $allowed=['action','agent_id','conversation_id','contact_id','event_id','date','time','timezone','recurrence','duration_minutes'];
    if(array_diff(array_keys($input),$allowed))vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Choose supported schedule details.');
    $scope=vp3_phone_contact_private_v1($pdo,$scope,$input);
    $contact=vp3_phone_workspace_id_v1($input['contact_id']??null);
    vp3_phone_contact_row_v1($pdo,$scope,$contact);
    $id=vp3_phone_workspace_id_v1($input['event_id']??0,true);
    $old=$id>0?vp3_phone_contact_schedule_event_v1($pdo,$scope,$contact,$id):null;
    if(is_string($input['duration_minutes']??null)&&preg_match('/^(?:[1-9]|[1-5][0-9]|60)$/D',$input['duration_minutes']))$input['duration_minutes']=(int)$input['duration_minutes'];
    ['range'=>$range]=vp3_phone_contact_schedule_range_v1($input);
    $start=user_calendar_validate_utc_v1300($range['start_at_utc'])->getTimestamp();
    $anchor=$old&&in_array($old['recurrence'],['daily','weekly'],true)&&$input['recurrence']!=='none'
        &&user_calendar_validate_utc_v1300($old['start_at_utc'])->setTimezone(new DateTimeZone($old['timezone']))->format('Y-m-d')===$input['date'];
    if(($start<$now+60&&!$anchor)||$start>$now+365*86400)
        vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Schedule the first call at least one minute from now, within the next year.');
    $candidate=$range+['id'=>$id,'status'=>'active','recurrence'=>$input['recurrence']];
    $rows=user_calendar_occurrences_v1340($candidate,gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',$now+369*86400));
    $zone=new DateTimeZone($range['timezone']);$items=[];
    foreach($rows as $row){
        $date=user_calendar_validate_utc_v1300($row['start_at_utc']);
        // A current occurrence can overlap now. It cannot be a new future call preview.
        if($date->getTimestamp()<$now+60)continue;
        $items[]=['start_at'=>$date->format(DATE_ATOM),'label'=>$date->setTimezone($zone)->format('D, M j, Y, g:i A T')];
        if(count($items)===3)break;
    }
    if(!$items)vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Choose an upcoming call time.');
    return ['timezone'=>$range['timezone'],'recurrence'=>$input['recurrence'],'items'=>$items,'execution_enabled'=>false];
}

function vp3_phone_schedule_recovery_mutation_v1(int $owner,int $event,int $start): string
{
    // Stable across tabs, forms and lost replies: at most one replacement per occurrence.
    return 'recover-'.hash('sha256',$owner.'|'.$event.'|'.$start);
}

/** Current reads under the owner's lock also fence a stale MySQL transaction snapshot. */
function vp3_phone_schedule_recovery_source_v1(PDO $pdo,array $scope,int $contact,int $id,int $start): array
{
    $lock=$pdo->inTransaction()?vp3_phone_workspace_lock_v1($pdo):'';
    $q=$pdo->prepare('SELECT * FROM user_calendar_events WHERE owner_user_id=? AND id=?'.$lock);
    $q->execute([$scope['owner_user_id'],$id]);$event=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$event||!vp3_phone_contact_schedule_bound_v1($event,$scope,$contact))
        vp3_phone_workspace_error_v1('phone_schedule_recovery_unavailable',404,'This scheduled call result is unavailable.');
    $q=$pdo->prepare('SELECT * FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=? AND event_id=?'.$lock);
    $q->execute([$scope['owner_user_id'],$id]);$assignment=$q->fetch(PDO::FETCH_ASSOC)?:null;$q->closeCursor();
    $q=$pdo->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?'.$lock);
    $q->execute([$scope['owner_user_id'],$id,$start]);$receipt=$q->fetch(PDO::FETCH_ASSOC)?:null;$q->closeCursor();
    $private=$receipt??$assignment;
    if($scope['conversation_id']<1||($receipt&&(int)$receipt['contact_id']!==$contact)
        ||($private&&((int)$private['conversation_id']!==$scope['conversation_id']||(int)$private['chat_agent_id']!==$scope['agent_id'])))
        vp3_phone_workspace_error_v1('phone_schedule_recovery_unavailable',404,'Open the private Chat where this call was scheduled.');
    // A Calendar-only observation has no receipt. Accept only its actual single-call start.
    if(!$receipt&&($event['recurrence']!=='none'||$start!==user_calendar_validate_utc_v1300($event['start_at_utc'])->getTimestamp()))
        vp3_phone_workspace_error_v1('phone_schedule_recovery_unavailable',404,'This scheduled call result is unavailable.');
    $q=$pdo->prepare('SELECT * FROM phone_operator_carrier_attempts_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?'.$lock);
    $q->execute([$scope['owner_user_id'],$id,$start]);$attempt=$q->fetch(PDO::FETCH_ASSOC)?:null;$q->closeCursor();
    $call=null;
    if($attempt&&$attempt['provider_sid']){
        $q=$pdo->prepare("SELECT public_id,state,ended_epoch,peer_e164,phone_number_id,provider_call_sid FROM phone_browser_calls_v1
            WHERE owner_user_id=? AND provider_call_sid=? AND transport_kind='operator_scheduled'".$lock);
        $q->execute([$scope['owner_user_id'],$attempt['provider_sid']]);$call=$q->fetch(PDO::FETCH_ASSOC)?:null;$q->closeCursor();
    }
    return ['event'=>$event,'assignment'=>$assignment,'receipt'=>$receipt,'attempt'=>$attempt,'call'=>$call];
}

/** Public recovery state contains no carrier identifiers, private route data or dial authority. */
function vp3_phone_schedule_recovery_info_v1(PDO $pdo,array $scope,int $contact,int $id,int $start,int $now,?array $source=null): array
{
    $blocked=static fn(string $message):array=>['state'=>'blocked','message'=>$message];
    try{
        $source??=vp3_phone_schedule_recovery_source_v1($pdo,$scope,$contact,$id,$start);
        ['event'=>$event,'assignment'=>$a,'receipt'=>$r,'attempt'=>$attempt,'call'=>$call]=$source;
        $person=vp3_phone_contact_row_v1($pdo,$scope,$contact);
        $hash=hash('sha256','contact-schedule:'.$person['public_id'].':'.vp3_phone_schedule_recovery_mutation_v1($scope['owner_user_id'],$id,$start));
        $q=$pdo->prepare("SELECT e.* FROM user_calendar_events e WHERE e.owner_user_id=? AND e.source='user' AND e.source_reference LIKE ?".($pdo->inTransaction()?vp3_phone_workspace_lock_v1($pdo):''));
        $q->execute([$scope['owner_user_id'],VP3_OPERATOR_CALENDAR_PREFIX_V1.$contact.':%:'.$hash]);$replacement=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if($replacement){
            $q=$pdo->prepare('SELECT conversation_id,chat_agent_id FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=? AND event_id=?'.($pdo->inTransaction()?vp3_phone_workspace_lock_v1($pdo):''));
            $q->execute([$scope['owner_user_id'],$replacement['id']]);$binding=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if(!$binding||(int)$binding['conversation_id']!==$scope['conversation_id']||(int)$binding['chat_agent_id']!==$scope['agent_id'])return $blocked('A replacement was already saved. Open its original private Chat.');
            return ['state'=>'scheduled','event_id'=>(int)$replacement['id'],'message'=>$replacement['status']==='active'?'A replacement call is already saved.':'The replacement was canceled. Create a new schedule if you still want to call.',
                'url'=>url('/calendar-event.php?id='.(int)$replacement['id'])];
        }
        if($event['status']!=='active')return $blocked('This schedule was canceled. Create a new schedule if you still want to call.');
        if($a&&((int)$a['conversation_id']!==$scope['conversation_id']||(int)$a['chat_agent_id']!==$scope['agent_id']
            ||!hash_equals($a['event_revision'],section12_revision($event))||($r&&(int)$a['revision']!==(int)$r['assignment_revision'])))
            return $blocked('The schedule or assignment changed. Review the current schedule before calling again.');
        if(vp3_operator_recipient_opted_out_v1($pdo,$scope['owner_user_id'],hash('sha256',vp3_phone_caller_contacts_e164_v1($person['phone'])),$pdo->inTransaction()))
            return $blocked('A recorded do-not-call request blocks this number.');
        if($attempt){
            // A timeout can follow carrier acceptance. Only a confirmed terminal, unanswered call
            // or a committed pre-transport veto can make this occurrence safe to replace.
            $terminal=['carrier_busy'=>'busy','carrier_no_answer'=>'no_answer','carrier_failed'=>'failed','carrier_canceled'=>'canceled','ended_before_consent'=>'completed','answer_no_input'=>'completed'];
            $ended=$r&&$r['state']==='ended'&&isset($terminal[$r['reason']])&&$attempt['state']==='submitted'
                &&$call&&$call['state']===$terminal[$r['reason']]&&(int)$call['ended_epoch']>0;
            $veto=$r&&$r['state']==='blocked'&&$attempt['state']==='blocked'&&!$attempt['provider_sid']&&!$attempt['call_public_id'];
            if(!$ended&&!$veto){
                if(in_array($attempt['state'],['submitting','uncertain'],true))return $blocked('Carrier acceptance is uncertain. Wait for a confirmed call result before retrying.');
                if($r&&$r['state']==='ended'&&$r['reason']==='answer_declined')return $blocked('The recipient declined this conversation. It cannot be retried from history.');
                if($r&&$r['state']==='ended'&&!isset($terminal[$r['reason']]))return $blocked('This call already reached the recipient. Review its result before scheduling another conversation.');
                return $blocked('The carrier accepted this call, but a matching finished call result is not available yet. Refresh its status before retrying.');
            }
        }else{
            if($r&&!in_array($r['state'],['prepared','blocked','missed'],true))return $blocked('This saved result cannot safely authorize a replacement. Review the call status before scheduling another call.');
            if(($r?(int)$r['end_epoch']:user_calendar_validate_utc_v1300($event['end_at_utc'])->getTimestamp())>$now)
                return $blocked('The original call window is still open. Refresh its result after the window ends.');
        }
        if($a){
            $line=vp3_phone_workspace_number_v1($pdo,$scope,(int)$a['number_id']);
            if(!hash_equals($a['destination_hash'],hash('sha256',vp3_phone_caller_contacts_e164_v1($person['phone'])))
                ||!hash_equals($a['line_binding'],hash('sha256',$line['provider_sid'].'|'.$line['phone_e164'])))
                return $blocked('The contact or assigned line changed. Review the contact and create a new schedule.');
        }
        $public=vp3_phone_contact_schedule_public_v1($event,$now);
        if(!$public['editable'])return $blocked('Open this event in Calendar to review its additional details.');
        return ['state'=>'ready','revision'=>section12_revision($source),'event_id'=>$id,'start_epoch'=>$start,'number_id'=>(int)($a['number_id']??0),
            'timezone'=>$public['timezone'],'duration_minutes'=>$public['duration_minutes'],'objectives'=>$public['objectives'],
            'message'=>$event['recurrence']==='none'?'Save one replacement call; the original result stays in history.':'Save one replacement call; the repeating schedule stays unchanged.'];
    }catch(VP3PhoneWorkspaceException){return $blocked('The saved call, contact or assigned line is unavailable. Reload Phone.');}
    catch(PDOException){return $blocked('Run Database Upgrade to enable scheduled call recovery.');}
}

/** One explicit replacement, using native Save admission, owner serialization and idempotency. */
function vp3_phone_schedule_recover_v1(PDO $pdo,array $scope,array $input,int $now): array
{
    $allowed=['action','csrf_token','agent_id','conversation_id','contact_id','contact_revision','number_id','source_event_id','source_start_epoch','source_revision','date','time','timezone','duration_minutes','objectives','confirmed'];
    if(array_diff(array_keys($input),$allowed)||($input['confirmed']??null)!==true)
        vp3_phone_workspace_error_v1('phone_schedule_recovery_invalid',422,'Review and save one replacement call.');
    $contact=vp3_phone_workspace_id_v1($input['contact_id']??null);$id=vp3_phone_workspace_id_v1($input['source_event_id']??null);
    $start=vp3_phone_workspace_id_v1($input['source_start_epoch']??null);$revision=$input['source_revision']??null;
    if(!is_string($revision)||!preg_match('/^[a-f0-9]{64}$/D',$revision))vp3_phone_workspace_error_v1('phone_schedule_recovery_changed',409,'Reload the latest call result before retrying.');
    // This endpoint owns its transaction: it never inherits a pre-lock MySQL consistent snapshot.
    if($pdo->inTransaction())vp3_phone_workspace_error_v1('phone_schedule_recovery_changed',409,'Reload the latest call result before retrying.');
    return section12_owner_transaction($pdo,$scope['owner_user_id'],function()use($pdo,$scope,$input,$contact,$id,$start,$revision,$now):array{
        $scope=vp3_phone_contact_private_v1($pdo,$scope,$input);
        $source=vp3_phone_schedule_recovery_source_v1($pdo,$scope,$contact,$id,$start);
        if(!hash_equals(section12_revision($source),$revision))vp3_phone_workspace_error_v1('phone_schedule_recovery_changed',409,'The call result changed. Reload it before retrying.');
        $info=vp3_phone_schedule_recovery_info_v1($pdo,$scope,$contact,$id,$start,$now,$source);
        if($info['state']==='blocked')vp3_phone_workspace_error_v1('phone_schedule_recovery_blocked',409,$info['message']);
        $number=vp3_phone_workspace_id_v1($input['number_id']??null);
        if($source['assignment']&&(int)$source['assignment']['number_id']!==$number)
            vp3_phone_workspace_error_v1('phone_schedule_recovery_changed',409,'Select the original assigned line before retrying this call.');
        $save=array_diff_key($input,array_flip(['source_event_id','source_start_epoch','source_revision']));
        $save=array_replace($save,['action'=>'save_phone_contact_schedule','event_id'=>0,'expected_revision'=>'','recurrence'=>'none',
            'operator_call'=>true,'assignment_revision'=>0,'mutation_id'=>vp3_phone_schedule_recovery_mutation_v1($scope['owner_user_id'],$id,$start)]);
        return vp3_phone_contact_schedule_save_v1($pdo,$scope,$save,$now)+['recovery_source'=>['event_id'=>$id,'start_epoch'=>$start]];
    });
}
