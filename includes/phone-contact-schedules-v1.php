<?php
declare(strict_types=1);

/** Native Calendar call schedules; a reminder alone never authorizes dialing. */
require_once __DIR__.'/phone-contact-management-v1.php';
require_once __DIR__.'/agent-operator-calendar-v1.php';

function vp3_phone_contact_schedule_ready_v1(PDO $pdo): bool
{
    if(!vp3_operator_calendar_ready_v1($pdo))return false;
    try{$pdo->query('SELECT id,owner_user_id,created_by_user_id,created_by_agent_id,title,description,location,start_at_utc,end_at_utc,timezone,all_day,recurrence,agent_notifications,source,source_reference,status,cancelled_at,created_at,updated_at FROM user_calendar_events WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function vp3_phone_contact_schedule_bound_v1(array $event,array $scope,int $contact): bool
{
    if((int)$event['owner_user_id']!==$scope['owner_user_id']||$event['source']!=='user'
        ||!preg_match('/^operator-call-v1:([1-9][0-9]{0,14}):([1-9][0-9]{0,14}):[a-f0-9]{64}$/D',(string)$event['source_reference'],$parts))return false;
    return (int)$parts[1]===$contact&&($scope['agent_id']===0||(int)$parts[2]===$scope['agent_id']);
}
function vp3_phone_contact_schedule_public_v1(array $event,int $now): array
{
    $zone=new DateTimeZone((string)$event['timezone']);
    $start=user_calendar_validate_utc_v1300((string)$event['start_at_utc']);$end=user_calendar_validate_utc_v1300((string)$event['end_at_utc']);
    $next=user_calendar_occurrences_v1340($event,gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',$now+370*86400));
    $upcoming=$next[0]??null;$date=$start->setTimezone($zone);
    $duration=max(1,(int)(($end->getTimestamp()-$start->getTimestamp())/60));
    $editable=empty($event['all_day'])&&$duration<=60&&mb_strlen((string)($event['description']??''))<=2000
        &&in_array($zone->getName(),DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true);
    return ['event_id'=>(int)$event['id'],'revision'=>section12_revision($event),'title'=>(string)$event['title'],
        'date'=>$date->format('Y-m-d'),'time'=>$date->format('H:i'),'timezone'=>$zone->getName(),
        'recurrence'=>(string)($event['recurrence']??'none'),'duration_minutes'=>$duration,'editable'=>$editable,
        'objectives'=>(string)($event['description']??''),'status'=>(string)$event['status'],
        'next_at'=>$upcoming?user_calendar_validate_utc_v1300($upcoming['start_at_utc'])->format(DATE_ATOM):'',
        'next_label'=>$upcoming?user_calendar_validate_utc_v1300($upcoming['start_at_utc'])->setTimezone($zone)->format('D, M j, g:i A T'):'',
        'url'=>url('/calendar-event.php?id='.(int)$event['id']),'execution_enabled'=>false];
}
function vp3_phone_contact_schedule_book_v1(PDO $pdo,array $scope,int $contact,int $now): array
{
    $empty=['available'=>false,'execution_enabled'=>false,'items'=>[]];
    if(!vp3_phone_contact_schedule_ready_v1($pdo))return $empty;
    $q=$pdo->prepare("SELECT * FROM user_calendar_events WHERE owner_user_id=? AND source='user' AND source_reference LIKE ?
        AND status='active' AND (end_at_utc>? OR recurrence IN ('daily','weekly')) ORDER BY start_at_utc,id LIMIT 51");
    $prefix=VP3_OPERATOR_CALENDAR_PREFIX_V1.$contact.':'.($scope['agent_id']>0?$scope['agent_id'].':':'').'%';
    $q->execute([$scope['owner_user_id'],$prefix,gmdate('Y-m-d H:i:s',$now)]);$items=[];
    $assignments=[];
    $history=[];
    $assignable=vp3_operator_schedule_assignment_ready_v1($pdo)&&$scope['conversation_id']>0;
    if($assignable){
        $a=$pdo->prepare('SELECT event_id,revision,event_revision,enabled,destination_hash,conversation_id,chat_agent_id,next_due_epoch FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=? AND contact_id=?');
        $a->execute([$scope['owner_user_id'],$contact]);
        $assignments=array_column($a->fetchAll(PDO::FETCH_ASSOC),null,'event_id');
        $history=vp3_operator_schedule_receipts_v1($pdo,$scope,$contact)['items'];
        $recent=[];
        foreach($history as $receipt)$recent[$receipt['event_id']]??=$receipt;
        $person=vp3_phone_contact_row_v1($pdo,$scope,$contact);
        $destinationHash=hash('sha256',vp3_phone_caller_contacts_e164_v1((string)$person['phone']));
    }
    if($assignable){
        // An unassigned reminder or a worker that never reached an assignment must not
        // disappear once its Calendar time passes. These are Calendar observations,
        // never fabricated carrier/worker receipts. Existing receipts keep their Chat.
        $past=$pdo->prepare("SELECT e.* FROM user_calendar_events e WHERE e.owner_user_id=? AND e.source='user'
            AND e.source_reference LIKE ? AND e.start_at_utc<=?
            AND NOT EXISTS(SELECT 1 FROM phone_operator_occurrences_v1 o WHERE o.owner_user_id=e.owner_user_id AND o.event_id=e.id)
            ORDER BY e.start_at_utc DESC,e.id DESC LIMIT 20");
        $past->execute([$scope['owner_user_id'],$prefix,gmdate('Y-m-d H:i:s',$now)]);
        foreach($past->fetchAll(PDO::FETCH_ASSOC) as $event){
            if(!vp3_phone_contact_schedule_bound_v1($event,$scope,$contact))continue;
            $a=$assignments[$event['id']]??null;
            if($a&&((int)$a['conversation_id']!==$scope['conversation_id']||(int)$a['chat_agent_id']!==$scope['agent_id']||(int)$a['next_due_epoch']>$now))continue;
            $reason='operator_not_assigned';$state='reminder';
            if($event['status']!=='active'){$reason='schedule_canceled';$state='canceled';}
            elseif(!empty($a['enabled'])){
                $state='not_observed';
                $reason=$a['event_revision']!==section12_revision($event)?'assignment_changed':
                    (user_calendar_validate_utc_v1300($event['end_at_utc'])->getTimestamp()<=$now?'window_unobserved':'worker_not_observed');
            }
            $history[]=['event_id'=>(int)$event['id'],'start_epoch'=>user_calendar_validate_utc_v1300($event['start_at_utc'])->getTimestamp(),
                'state'=>$state,'reason'=>$reason,'observed_epoch'=>0];
        }
        usort($history,static fn(array $a,array $b):int=>((int)$b['start_epoch']<=>(int)$a['start_epoch'])?:((int)$b['event_id']<=>(int)$a['event_id']));
        $history=array_slice($history,0,20);
    }
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $event){
        if(!vp3_phone_contact_schedule_bound_v1($event,$scope,$contact))continue;
        $item=vp3_phone_contact_schedule_public_v1($event,$now);
        if($assignable){
            $a=$assignments[$event['id']]??null;
            if(isset($recent[$event['id']]))$item['last_occurrence']=$recent[$event['id']];
            $item['assignment_revision']=(int)($a['revision']??0);
            $item['operator_assignment']=empty($a['enabled'])?'off':($a['event_revision']===$item['revision']&&$a['destination_hash']===$destinationHash?'assigned':'review');
        }
        $items[]=$item;
    }
    if($assignable){
        require_once __DIR__.'/phone-schedule-recovery-v1.php';
        foreach($history as &$receipt)$receipt['recovery']=vp3_phone_schedule_recovery_info_v1($pdo,$scope,$contact,(int)$receipt['event_id'],(int)$receipt['start_epoch'],$now);
        unset($receipt);
    }
    usort($items,static fn(array $a,array $b):int=>strcmp($a['next_at'],$b['next_at'])?:($a['event_id']<=>$b['event_id']));
    return ['available'=>true,'execution_enabled'=>false,'items'=>array_slice($items,0,20),'limited'=>count($items)>20]+($assignable?['history'=>$history]:[]);
}
function vp3_phone_contact_schedule_event_v1(PDO $pdo,array $scope,int $contact,int $id): array
{
    $event=user_calendar_event_v1300($pdo,$scope['owner_user_id'],$id);
    if(!$event||!vp3_phone_contact_schedule_bound_v1($event,$scope,$contact))
        vp3_phone_workspace_error_v1('phone_contact_schedule_unavailable',404,'This scheduled call is unavailable.');
    return $event;
}

/** The reviewed Save action stores the Calendar event and its Operator setting in one transaction. */
function vp3_phone_contact_schedule_operator_v1(PDO $pdo,array $scope,array $input,array $event,array $person,array $line,int $now,bool $replay=false): array
{
    $public=vp3_phone_contact_schedule_public_v1($event,$now);
    if(!array_key_exists('operator_call',$input))return $public;
    $expected=$input['assignment_revision'];$enabled=$input['operator_call'];
    if(!vp3_operator_schedule_assignment_ready_v1($pdo)){
        if(!$enabled&&$expected===0&&(int)($input['event_id']??0)===0)return $public+['operator_assignment'=>'off','assignment_revision'=>0];
        vp3_phone_workspace_error_v1('phone_contact_schedule_upgrade',409,'Open a saved private Chat and run Database Upgrade before saving an Operator call.');
    }
    $q=$pdo->prepare('SELECT * FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=? AND event_id=?');
    $q->execute([$scope['owner_user_id'],(int)$event['id']]);$prior=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if($scope['conversation_id']<1){
        if(!$enabled&&$expected===0&&!$prior)return $public+['operator_assignment'=>'off','assignment_revision'=>0];
        vp3_phone_workspace_error_v1('phone_contact_schedule_upgrade',409,'Open the saved private Chat before changing an Operator call.');
    }
    if($replay){
        // Only the exact original result can acknowledge a repeated create. A later edit or
        // a changed setting cannot turn a lost-response retry into a new call authorization.
        $same=!$prior&&!$enabled&&$expected===0;
        if($prior)$same=(int)$prior['revision']===$expected+1&&(bool)$prior['enabled']===$enabled
            &&(int)$prior['contact_id']===(int)$person['id']&&(int)$prior['number_id']===(int)$line['id']
            &&(int)$prior['conversation_id']===$scope['conversation_id']&&(int)$prior['chat_agent_id']===$scope['agent_id']
            &&hash_equals($prior['event_revision'],section12_revision($event))
            &&hash_equals($prior['destination_hash'],hash('sha256',vp3_phone_caller_contacts_e164_v1((string)$person['phone'])))
            &&hash_equals($prior['line_binding'],hash('sha256',$line['provider_sid'].'|'.$line['phone_e164']));
        if(!$same)vp3_phone_workspace_error_v1('phone_contact_schedule_changed',409,'The Operator setting changed. Reload the schedule before saving again.');
    }else{
        if($enabled){
            require_once __DIR__.'/agent-operator-admission-v1.php';
            $policy=vp3_operator_auto_call_row_v1($pdo,$scope,(int)$person['id'],(int)$line['agent_id']);
            if(!$policy||!$policy['enabled'])vp3_phone_workspace_error_v1('phone_contact_operator_permission',409,'Turn on Auto Call for this contact in Calling permissions, then save the Operator call.');
            $bound=vp3_operator_admission_context_v1($pdo,$scope,['contact_id'=>(int)$person['id'],'number_id'=>(int)$line['id'],'expected_revision'=>(int)$policy['revision']]);
            $block=vp3_operator_admission_policy_block_v1($pdo,$scope,$bound);
            if($block!=='')vp3_phone_workspace_error_v1('phone_contact_operator_permission',409,$block.' Review Calling permissions before saving.');
            require_once __DIR__.'/agent-operator-occurrences-v1.php';
            $due=vp3_operator_next_occurrence_v1($event,$now);
            $settings=$policy;$settings['max_duration_seconds']=min((int)$policy['max_duration_seconds'],
                user_calendar_validate_utc_v1300($event['end_at_utc'])->getTimestamp()-user_calendar_validate_utc_v1300($event['start_at_utc'])->getTimestamp());
            if($due>0&&!vp3_operator_admission_window_v1($settings,$due))
                vp3_phone_workspace_error_v1('phone_contact_operator_hours',409,'This call is outside your saved calling hours ('.$policy['window_start'].'–'.$policy['window_end'].' '.$policy['timezone'].'). Review Calling permissions or choose another time.');
        }
        vp3_operator_schedule_assign_v1($pdo,$scope,[
            'agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id'],
            'contact_id'=>(int)$person['id'],'number_id'=>(int)$line['id'],'event_id'=>(int)$event['id'],
            'expected_revision'=>section12_revision($event),'assignment_revision'=>$expected,'enabled'=>$enabled,
            'expected_destination'=>vp3_phone_caller_contacts_e164_v1((string)$person['phone']),'expected_line'=>$line['phone_e164'],
        ],$now);
        $q->execute([$scope['owner_user_id'],(int)$event['id']]);$prior=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    }
    return $public+['operator_assignment'=>$enabled?'assigned':'off','assignment_revision'=>(int)($prior['revision']??0)];
}
/** Parse exactly the same wall time for preview and Save, including missing DST times. */
function vp3_phone_contact_schedule_range_v1(array $input): array
{
    $date=$input['date']??null;$time=$input['time']??null;$timezone=$input['timezone']??null;$recurrence=$input['recurrence']??null;$duration=$input['duration_minutes']??null;
    if(!is_string($date)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$date)||!is_string($time)||!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time)
        ||!is_string($timezone)||!in_array($timezone,DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true)
        ||!in_array($recurrence,['none','daily','weekly'],true)||!is_int($duration)||$duration<1||$duration>60)
        vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Choose a date, time, time zone, repeat option and call length from 1 to 60 minutes.');
    try{$range=user_calendar_local_range_v1300(['date'=>$date,'start_time'=>$time,'timezone'=>$timezone,'duration_minutes'=>$duration]);}
    catch(RuntimeException){vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Choose a valid date and time in this time zone. That local time may not exist.');}
    // The Calendar helper defaults short events to five minutes; preserve the explicitly reviewed call length.
    $start=user_calendar_validate_utc_v1300($range['start_at_utc'])->getTimestamp();
    $range['end_at_utc']=gmdate('Y-m-d H:i:s',$start+$duration*60);
    $endLocal=(new DateTimeImmutable('@'.($start+$duration*60)))->setTimezone(new DateTimeZone($timezone));
    $local=['date'=>$date,'start_time'=>$time,'end_date'=>$endLocal->format('Y-m-d'),'end_time'=>$endLocal->format('H:i'),'timezone'=>$timezone,'expected_revision'=>$input['expected_revision']??''];
    try{$roundTrip=user_calendar_local_range_v1300($local);}
    catch(RuntimeException){vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'This call crosses a daylight-saving time change. Choose a time outside that change.');}
    if($roundTrip['start_at_utc']!==$range['start_at_utc']||$roundTrip['end_at_utc']!==$range['end_at_utc'])
        vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'This call crosses a daylight-saving time change. Choose a time outside that change.');
    return ['range'=>$range,'local'=>$local];
}

function vp3_phone_schedule_check_conflicts_v1(PDO $pdo,array $scope,int $now,int $start,array $range,string $recurrence,int $duration,int $id): void
{
    // All reminders use the canonical recurrence projection and Calendar/bookings conflict check.
    $fromEpoch=max($now,$start);$fromDate=gmdate('Y-m-d H:i:s',$fromEpoch);
    $until=$recurrence==='none'?$start+$duration*60:$fromEpoch+90*86400;
    $candidate=['id'=>$id,'status'=>'active','start_at_utc'=>$range['start_at_utc'],'end_at_utc'=>$range['end_at_utc'],'timezone'=>$range['timezone'],'recurrence'=>$recurrence];
    $occurrences=user_calendar_occurrences_v1340($candidate,$fromDate,gmdate('Y-m-d H:i:s',$until));
    $events=user_calendar_events_v1300($pdo,$scope['user'],$fromDate,gmdate('Y-m-d H:i:s',$until),false);
    foreach($events as $event){
        if($id>0&&$event['kind']==='event'&&(int)$event['id']===$id)continue;
        $from=user_calendar_validate_utc_v1300($event['start_at_utc'])->getTimestamp();$to=user_calendar_validate_utc_v1300($event['end_at_utc'])->getTimestamp();
        foreach($occurrences as $occurrence){$a=user_calendar_validate_utc_v1300($occurrence['start_at_utc'])->getTimestamp();$b=user_calendar_validate_utc_v1300($occurrence['end_at_utc'])->getTimestamp();
            if($a<$to&&$b>$from)vp3_phone_workspace_error_v1('phone_contact_schedule_conflict',409,'A scheduled time conflicts with your Cloud Calendar. Choose another time.');}
    }
}

function vp3_phone_contact_schedule_save_v1(PDO $pdo,array $scope,array $input,int $now): array
{
    $allowed=['action','csrf_token','agent_id','conversation_id','contact_id','contact_revision','number_id','event_id','expected_revision','mutation_id','date','time','timezone','recurrence','duration_minutes','objectives','confirmed','operator_call','assignment_revision','return_anchor'];
    if(array_diff(array_keys($input),$allowed)||($input['confirmed']??null)!==true)
        vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Review and save the scheduled call.');
    $contact=vp3_phone_workspace_id_v1($input['contact_id']??null);$id=vp3_phone_workspace_id_v1($input['event_id']??0,true);
    if(array_key_exists('operator_call',$input)){
        if(!is_bool($input['operator_call'])||!is_int($input['assignment_revision']??null)||$input['assignment_revision']<0||$input['assignment_revision']>=9007199254740991)
            vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Review the Operator setting before saving this call.');
    }elseif(array_key_exists('assignment_revision',$input))vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Choose whether Operator makes this call.');
    $number=vp3_phone_workspace_id_v1($input['number_id']??null);$revision=$input['contact_revision']??null;$expected=$input['expected_revision']??'';
    if(!is_string($revision)||!preg_match('/^[a-f0-9]{64}$/D',$revision)||!is_string($expected)
        ||($id>0&&!preg_match('/^[a-f0-9]{64}$/D',$expected))||($id===0&&$expected!==''))
        vp3_phone_workspace_error_v1('phone_contact_changed',409,'Reload the contact and schedule before saving.');
    $mutation=$input['mutation_id']??null;
    if(!is_string($mutation)||!preg_match('/^[A-Za-z0-9_-]{16,80}$/D',$mutation))
        vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Open a fresh schedule form.');
    $recurrence=$input['recurrence']??null;$duration=$input['duration_minutes']??null;
    $expected=$input['expected_revision']??'';
    ['range'=>$range,'local'=>$local]=vp3_phone_contact_schedule_range_v1($input);
    $start=user_calendar_validate_utc_v1300($range['start_at_utc'])->getTimestamp();
    $objectives=vp3_phone_contact_text_v1($input['objectives']??'','call notes and objectives',2000,false,true);
    if(($input['operator_call']??false)&&$objectives==='')$objectives='Check in and ask how things are going.';
    if(!vp3_phone_contact_schedule_ready_v1($pdo))vp3_phone_workspace_error_v1('phone_contact_schedule_upgrade',503,'Run the Cloud Calendar upgrade to save scheduled calls.');
    return section12_owner_transaction($pdo,$scope['owner_user_id'],function()use($pdo,$scope,$input,$contact,$id,$number,$revision,$expected,$mutation,$range,$recurrence,$duration,$objectives,$now,$start,$local):array{
        $scope=vp3_phone_contact_private_v1($pdo,$scope,$input);$person=vp3_phone_contact_row_v1($pdo,$scope,$contact);
        if(!hash_equals(section12_revision($person),$revision))vp3_phone_workspace_error_v1('phone_contact_changed',409,'This contact changed. Reload it before saving a schedule.');
        $line=vp3_phone_workspace_number_v1($pdo,$scope,$number);
        $anchor=null;
        if(array_key_exists('return_anchor',$input)){
            if(!vp3_phone_return_links_ready_v1($pdo))vp3_phone_workspace_error_v1('phone_upgrade_required',503,'Run Database Upgrade to schedule callbacks.');
            $anchor=vp3_phone_workspace_id_v1($input['return_anchor']);
            $outstanding=array_column(vp3_phone_returns_v1($pdo,$scope,[$line]),null,'anchor')[$anchor]??null;
            if($id||$recurrence!=='none'||!$outstanding||$outstanding['peer_e164']!==vp3_phone_caller_contacts_e164_v1((string)$person['phone']))
                throw new RuntimeException('This callback changed. Refresh Calls to return.',409);
        }
        $old=$id>0?vp3_phone_contact_schedule_event_v1($pdo,$scope,$contact,$id):null;
        if($old&&($old['status']!=='active'||!hash_equals(section12_revision($old),$expected)))vp3_phone_workspace_error_v1('phone_contact_schedule_changed',409,'This schedule changed. Reload it before saving.');
        $source=VP3_OPERATOR_CALENDAR_PREFIX_V1.$contact.':'.(int)$line['agent_id'].':'.hash('sha256','contact-schedule:'.$person['public_id'].':'.$mutation);
        $title='Call '.mb_substr((string)$person['name'],0,120);
        $values=$range+['title'=>$title,'description'=>$objectives,'location'=>'','all_day'=>false,'recurrence'=>$recurrence,'agent_notifications'=>true];
        if(!$old){
            $q=$pdo->prepare("SELECT * FROM user_calendar_events WHERE owner_user_id=? AND source='user' AND source_reference=? LIMIT 1");$q->execute([$scope['owner_user_id'],$source]);$replay=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if($replay){
                foreach(['title','description','start_at_utc','end_at_utc','timezone','recurrence'] as $key)if((string)$replay[$key]!==$values[$key])vp3_phone_workspace_error_v1('phone_contact_schedule_changed',409,'This schedule request was already saved with different details. Reload the schedules.');
                if($replay['status']!=='active')vp3_phone_workspace_error_v1('phone_contact_schedule_changed',409,'This schedule was canceled. Create a new schedule.');
                return ['schedule'=>vp3_phone_contact_schedule_operator_v1($pdo,$scope,$input,$replay,$person,$line,$now,true),'created'=>false,'execution_enabled'=>false];
            }
            if(isset($outstanding['scheduled_event_id']))throw new RuntimeException('A callback is already scheduled. Open it in Calendar.',409);
            $q=$pdo->prepare("SELECT COUNT(*) FROM user_calendar_events WHERE owner_user_id=? AND source='user' AND source_reference LIKE ? AND status='active' AND (end_at_utc>? OR recurrence IN ('daily','weekly'))");
            $q->execute([$scope['owner_user_id'],VP3_OPERATOR_CALENDAR_PREFIX_V1.$contact.':%',gmdate('Y-m-d H:i:s',$now)]);
            if((int)$q->fetchColumn()>=20)vp3_phone_workspace_error_v1('phone_contact_schedule_limit',422,'Keep up to 20 active schedules per contact. Cancel one before adding another.');
        }
        // An existing repeating series may keep its historical anchor when its notes or local time change.
        $keepsAnchor=$old&&in_array($old['recurrence'],['daily','weekly'],true)&&$recurrence!=='none'
            &&user_calendar_validate_utc_v1300((string)$old['start_at_utc'])->setTimezone(new DateTimeZone((string)$old['timezone']))->format('Y-m-d')===$input['date'];
        if(($start<$now+60&&!$keepsAnchor)||$start>$now+365*86400)
            vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Schedule the first call at least one minute from now, within the next year.');
        vp3_phone_schedule_check_conflicts_v1($pdo,$scope,$now,$start,$range,$recurrence,$duration,$id);
        if($old){
            $event=user_calendar_update_event_locked_v1300($pdo,$scope['user'],$id,$values+$local);
        }else $event=user_calendar_create_event_locked_v1300($pdo,$scope['user'],$values,'user',null,$source);
        if($anchor!==null){
            $pdo->prepare('DELETE FROM phone_return_schedules_v1 WHERE owner_user_id=? AND anchor=?')->execute([$scope['owner_user_id'],$anchor]);
            $pdo->prepare('INSERT INTO phone_return_schedules_v1(owner_user_id,anchor,event_id) VALUES(?,?,?)')->execute([$scope['owner_user_id'],$anchor,(int)$event['id']]);
        }
        return ['schedule'=>vp3_phone_contact_schedule_operator_v1($pdo,$scope,$input,$event,$person,$line,$now),'created'=>$old===null,'execution_enabled'=>false];
    });
}
function vp3_phone_contact_schedule_cancel_v1(PDO $pdo,array $scope,array $input,int $now): array
{
    if(array_diff(array_keys($input),['action','csrf_token','agent_id','conversation_id','contact_id','event_id','expected_revision','confirmed'])||($input['confirmed']??null)!==true)
        vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Confirm canceling this scheduled call.');
    $contact=vp3_phone_workspace_id_v1($input['contact_id']??null);$id=vp3_phone_workspace_id_v1($input['event_id']??null);$expected=$input['expected_revision']??null;
    if(!is_string($expected)||!preg_match('/^[a-f0-9]{64}$/D',$expected))vp3_phone_workspace_error_v1('phone_contact_schedule_changed',409,'Reload this schedule before canceling it.');
    if(!vp3_phone_contact_schedule_ready_v1($pdo))vp3_phone_workspace_error_v1('phone_contact_schedule_upgrade',503,'Run the Cloud Calendar upgrade to manage scheduled calls.');
    return section12_owner_transaction($pdo,$scope['owner_user_id'],function()use($pdo,$scope,$input,$contact,$id,$expected,$now):array{
        $scope=vp3_phone_contact_private_v1($pdo,$scope,$input);vp3_phone_contact_row_v1($pdo,$scope,$contact);
        $event=vp3_phone_contact_schedule_event_v1($pdo,$scope,$contact,$id);
        if(!hash_equals(section12_revision($event),$expected))vp3_phone_workspace_error_v1('phone_contact_schedule_changed',409,'This schedule changed. Reload it before canceling.');
        user_calendar_cancel_event_locked_v1300($pdo,$scope['user'],$id,$expected);
        return ['event_id'=>$id,'cancelled'=>true,'execution_enabled'=>false];
    });
}
