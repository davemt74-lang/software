<?php
declare(strict_types=1);
require_once __DIR__.'/phone-call-learning-v1.php';

/** Private owner-authored notes and approved preferences. Never store raw live audio or captions here. */
function vp3_call_review_install_v1(PDO $pdo):void
{
    vp3_call_learning_install_v1($pdo);
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_call_reviews_v1 (
      call_id BIGINT PRIMARY KEY, contact_id BIGINT NOT NULL, owner_user_id BIGINT NOT NULL, binding_key CHAR(64) NOT NULL,
      summary TEXT NOT NULL, notes TEXT NOT NULL, next_step TEXT NOT NULL, outcome VARCHAR(20) NOT NULL,
      revision INTEGER NOT NULL, updated_epoch BIGINT NOT NULL)".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_call_review_actions_v1 (
      action_key CHAR(64) PRIMARY KEY, call_id BIGINT NOT NULL, owner_user_id BIGINT NOT NULL,
      binding_key CHAR(64) NOT NULL, kind VARCHAR(24) NOT NULL, record_id BIGINT NOT NULL, created_epoch BIGINT NOT NULL)".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_call_coaching_v1 (
      binding_key CHAR(64) PRIMARY KEY, owner_user_id BIGINT NOT NULL, guidance TEXT NOT NULL,
      style VARCHAR(20) NOT NULL, revision INTEGER NOT NULL, updated_epoch BIGINT NOT NULL)".$suffix);
}
function vp3_call_review_ready_v1(PDO $pdo):bool
{
    try{
        $pdo->query('SELECT call_id,contact_id,binding_key,summary,notes,next_step,outcome,revision FROM phone_call_reviews_v1 WHERE 1=0');
        $pdo->query('SELECT action_key,binding_key,kind,record_id FROM phone_call_review_actions_v1 WHERE 1=0');
        $pdo->query('SELECT binding_key,guidance,style,revision FROM phone_call_coaching_v1 WHERE 1=0');
        $pdo->query('SELECT binding_key,call_id,owner_user_id,source_key,lesson,revision FROM phone_call_learning_v1 WHERE 1=0');
        $pdo->query('SELECT binding_key,owner_user_id,revision,settings_json FROM phone_call_improvements_v1 WHERE 1=0');
        $pdo->query('SELECT binding_key,owner_user_id,strategy_id,title,approach,revision FROM phone_call_strategies_v1 WHERE 1=0');
        $pdo->query('SELECT binding_key,owner_user_id,revision,method_key,call_kind,pause_phrase,call_limit,started_count,through_id FROM phone_call_guidance_v1 WHERE 1=0');
        $pdo->query('SELECT call_id,owner_user_id,binding_key,source_key,revision,method_key,call_kind,replies,pauses FROM phone_call_guidance_uses_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}
/** Assignment starts at unconfigured. Successful carrier setup sets voice_enabled
 * without changing status. This projection is only for private Operator reviews,
 * never for placing calls or changing the carrier configuration. */
function vp3_call_review_line_ready_v1(array $line):bool
{
    $status=$line['status']??null;
    return $status==='ready'||($status==='unconfigured'&&in_array($line['voice_enabled']??null,[1,'1',true],true));
}
function vp3_call_review_binding_v1(array $scope,array $line,string $peer,int $contact):string
{
    return hash('sha256',json_encode([$scope['owner_user_id'],$scope['conversation_id'],$scope['agent_id'],
        (int)$line['id'],(int)$line['agent_id'],$line['phone_e164'],$line['provider_sid']??'', $peer,$contact],JSON_THROW_ON_ERROR));
}
function vp3_call_review_read_v1(PDO $pdo,int $id,int $owner,string $key):array
{
    $q=$pdo->prepare('SELECT summary,notes,next_step,outcome,revision FROM phone_call_reviews_v1 WHERE call_id=? AND owner_user_id=? AND binding_key=?');
    $q->execute([$id,$owner,$key]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return ['summary'=>'','notes'=>'','next_step'=>'','outcome'=>'unreviewed','revision'=>0];
    $row['revision']=(int)$row['revision'];return $row;
}
function vp3_call_review_preference_v1(PDO $pdo,int $owner,string $key):array
{
    $q=$pdo->prepare('SELECT style,guidance,revision FROM phone_call_coaching_v1 WHERE owner_user_id=? AND binding_key=?');
    $q->execute([$owner,$key]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return ['style'=>'default','guidance'=>'','revision'=>0];
    $row['revision']=(int)$row['revision'];return $row;
}
function vp3_call_review_version_v1(array $input,array $row):int
{
    if(($input['revision']??null)!==$row['revision'])vp3_phone_workspace_error_v1('phone_review_conflict',409,'This review changed on another device. Copy your edits, then reload.');
    return $row['revision']+1;
}
function vp3_call_review_principal_v1(PDO $pdo,array $scope):array
{
    require_once __DIR__.'/agent-chat-boundary-v380.php';
    if(!function_exists('knowledge_retrieval_v162_owner_session'))require_once __DIR__.'/knowledge-retrieval-v162.php';
    if(!function_exists('user_agent_principal_v236'))require_once __DIR__.'/user-agent-system-v236.php';
    $agent=vp3_agent_chat_resolve_agent_v380($pdo,$scope['user'],$scope['agent_id']);
    $principal=vp3_agent_chat_principal_v380($scope['user'],$agent);
    if((int)($principal['agent_id']??0)!==$scope['agent_id'])vp3_phone_workspace_error_v1('phone_review_unavailable',403,'Return to the original private Chat.');
    return $principal;
}
/** A click creates one personal record. Nothing here places a call, sends mail or assigns Operator. */
function vp3_call_review_action_v1(PDO $pdo,array $scope,array $call,array $input,string $kind,string $key):array
{
    require_once __DIR__.'/agent-task-lists-v1.php';
    require_once __DIR__.'/agent-reminders-v1.php';
    $owner=$scope['owner_user_id'];$cid=$scope['conversation_id'];$user=$scope['user'];
    $principal=vp3_call_review_principal_v1($pdo,$scope);
    $title=vp3_phone_contact_text_v1($input['title']??null,'a follow-up title',190,true);
    $start=$kind==='task'?'':($input['start_local']??'');$zone=$kind==='task'?'':($input['timezone']??'');
    $duration=$kind==='appointment'?($input['duration']??0):0;
    if(!is_string($start)||!is_string($zone)||!is_int($duration)||($kind==='appointment'&&!in_array($duration,[15,30,45,60,90,120],true)))
        vp3_phone_workspace_error_v1('phone_review_invalid',422,'Choose a date, time and duration.');
    $identity=hash('sha256',json_encode([$key,$call['public_id'],$kind,$title,$start,$zone,$duration],JSON_THROW_ON_ERROR));
    if($kind==='task')vp3_task_list_authorize_v1($pdo,$user,$principal,$cid);
    if(!knowledge_retrieval_v162_owner_session($user,$principal))vp3_phone_workspace_error_v1('phone_review_unavailable',403,'Open your private Chat.');
    $q=$pdo->prepare('SELECT record_id FROM phone_call_review_actions_v1 WHERE action_key=? AND owner_user_id=? AND call_id=?');
    $q->execute([$identity,$owner,$call['id']]);$existing=(int)$q->fetchColumn();
    if($existing)return ['kind'=>$kind,'id'=>$existing,'repeat'=>true];
    if($kind==='task'){
        if(!vp3_task_lists_ready_v1($pdo))vp3_phone_workspace_error_v1('phone_review_upgrade',503,'Upgrade Tasks & Lists first.');
        $id=vp3_task_list_save_task_v1($pdo,$user,$principal,$title,null,'call-review:'.$identity,$cid);
    }else{
        try{$schedule=reminder_schedule_v1(['title'=>$title,'timezone'=>$zone,'start_local'=>$start,'delivery'=>'chat'],reminder_now_v1());}
        catch(InvalidArgumentException){vp3_phone_workspace_error_v1('phone_review_invalid',422,'Choose a valid future time in the displayed time zone.');}
        if($kind==='reminder'){
            unset($schedule['next_at']);
            if(!reminder_ready_v1($pdo))vp3_phone_workspace_error_v1('phone_review_upgrade',503,'Upgrade reminders first.');
            $r=reminder_execute_locked_v1($pdo,$owner,'operator:'.$cid,'call-review:'.$identity,$identity,['operation'=>'create','schedule'=>$schedule],[],$cid);
            $id=(int)($r['tool_receipt']['record_id']??0);
        }else{
            require_once __DIR__.'/user-calendar-v1300.php';
            $at=new DateTimeImmutable($schedule['next_at']);
            $event=user_calendar_create_event_locked_v1300($pdo,$user,['title'=>$title,'timezone'=>$zone,
                'start_at_utc'=>$at->format('Y-m-d H:i:s'),'end_at_utc'=>$at->modify('+'.$duration.' minutes')->format('Y-m-d H:i:s')],'user',null,'phone-review:'.$identity);
            $id=(int)($event['id']??0);
        }
    }
    if(!$id)vp3_phone_workspace_error_v1('phone_review_invalid',409,'The follow-up could not be verified. Reload before trying again.');
    $pdo->prepare('INSERT INTO phone_call_review_actions_v1(action_key,call_id,owner_user_id,binding_key,kind,record_id,created_epoch) VALUES(?,?,?,?,?,?,?)')
        ->execute([$identity,$call['id'],$owner,$key,$kind,$id,time()]);
    return ['kind'=>$kind,'id'=>$id,'repeat'=>false];
}

function vp3_call_review_unavailable_v1():never
{
    vp3_phone_workspace_error_v1('phone_review_unavailable',403,'Return to the original private Chat, number and call.');
}

function vp3_call_review_history_v1(PDO $pdo,array $scope,string $key,int $contact,int $exclude,string $binding):array
{
    $owner=$scope['owner_user_id'];$aid=$scope['agent_id'];
    $q=$pdo->prepare("SELECT r.call_id,r.summary,r.next_step,r.outcome,c.created_epoch FROM phone_call_reviews_v1 r
        JOIN phone_browser_calls_v1 c ON c.id=r.call_id AND c.owner_user_id=r.owner_user_id
        WHERE r.owner_user_id=? AND r.binding_key=? AND r.contact_id=? AND r.call_id<>?
        AND c.conversation_id=? AND c.chat_agent_id=? AND (r.summary<>'' OR r.next_step<>'')
        ORDER BY c.created_epoch DESC,c.id DESC LIMIT 5");
    $q->execute([$owner,$key,$contact,$exclude,$scope['conversation_id'],$aid]);
    $items=$q->fetchAll(PDO::FETCH_ASSOC);$tasks=[];
    require_once __DIR__.'/agent-task-lists-v1.php';
    $appointments=[];
    if(vp3_task_lists_ready_v1($pdo)&&personal_capability_has_v242('agent_brain.access',$scope['user'])){
        $principal=vp3_call_review_principal_v1($pdo,$scope);
        $q=$pdo->prepare("SELECT t.id,t.subject,t.metadata_json FROM phone_call_review_actions_v1 a
            JOIN agent_memory_items t ON t.id=a.record_id AND t.user_id=a.owner_user_id
            WHERE a.owner_user_id=? AND a.kind='task' AND a.binding_key=?
            AND t.is_active=1 AND t.memory_type='task' AND ".($aid?'t.user_agent_id=?':'t.user_agent_id IS NULL')." ORDER BY t.id DESC LIMIT 10");
        $q->execute([$owner,$binding,...($aid?[$aid]:[])]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $task){
            $meta=json_decode((string)$task['metadata_json'],true);
            if(($meta['task_status']??'open')==='open'&&vp3_task_controls_active_v1($pdo,$owner,$aid,'task',(int)$task['id'])
                &&vp3_task_list_task_allowed_v1($pdo,$scope['user'],$principal,(int)$task['id']))$tasks[]=$task['subject'];
        }
    }
    foreach($items as &$item)unset($item['call_id']);
    require_once __DIR__.'/user-calendar-v1300.php';
    if(user_calendar_schema_ready_v1300($pdo)){
        $q=$pdo->prepare("SELECT e.title,e.start_at_utc FROM phone_call_review_actions_v1 a
            JOIN user_calendar_events e ON e.id=a.record_id AND e.owner_user_id=a.owner_user_id
            WHERE a.owner_user_id=? AND a.binding_key=? AND a.kind='appointment' AND e.status='active' AND e.end_at_utc>?
            ORDER BY e.start_at_utc LIMIT 5");
        $q->execute([$owner,$binding,gmdate('Y-m-d H:i:s')]);
        $appointments=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    return ['history'=>$items,'tasks'=>$tasks,'appointments'=>$appointments];
}

// Only current, already-authorized triage headers. Never fetch mail bodies or open a provider connection here.
function vp3_call_review_mail_v1(PDO $pdo,array $scope,string $email):array
{
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))return [];
    try{
        require_once __DIR__.'/agent-connection-gmail-inbox-v1.php';
        require_once __DIR__.'/agent-connection-gmail-inbox-chat-delivery-v1.php';
        require_once __DIR__.'/agent-email-triage-v1.php';
        if(!agent_email_triage_ready_v1($pdo))return [];
        $mail=agent_connection_gmail_inbox_bound_scope_v1($pdo,$scope['user']);
        $bound=agent_email_triage_scope_v1($mail);
        if(!$bound||$bound[0]!==$scope['owner_user_id']||!agent_connection_gmail_inbox_chat_target_v1($pdo,$mail,$scope['agent_id'],$scope['conversation_id']))return [];
        return vp3_call_review_headers_v1($pdo,$bound,$email);
    }catch(RuntimeException){return [];}
}
function vp3_call_review_headers_v1(PDO $pdo,array $bound,string $email):array
{
    $q=$pdo->prepare("SELECT subject,received_ms FROM agent_email_triage_v1 WHERE owner_user_id=? AND connection_id=?
        AND grant_key=? AND sender_address=? ORDER BY received_ms DESC LIMIT 3");
    $q->execute([...$bound,strtolower(trim($email))]);return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_call_review_request_v1(PDO $pdo,array $scope,array $input):array
{
    require_once __DIR__.'/phone-contact-management-v1.php';
    vp3_phone_voicemail_require_private_v1();
    if(!$scope['conversation_id']||!vp3_call_review_ready_v1($pdo))vp3_call_review_unavailable_v1();
    $mode=$input['mode']??'';
    if(!in_array($mode,['app_layout','insights','practice','brief','load','coach','save','preference','learn','forget','strategy','remove_strategy','improvement','guidance','task','reminder','appointment'],true))vp3_call_review_unavailable_v1();
    return vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$input,$scope,$mode){
        $owner=$scope['owner_user_id'];$lock=vp3_phone_workspace_lock_v1($pdo);
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.$lock);$q->execute([$owner]);
        if(!$q->fetchColumn())vp3_call_review_unavailable_v1();$q->closeCursor();
        $scope=vp3_phone_contact_private_v1($pdo,$scope,$input);
        if($mode==='app_layout'){
            require_once __DIR__.'/phone-operator-app-v1.php';
            $line=vp3_phone_workspace_number_v1($pdo,$scope,vp3_phone_workspace_id_v1($input['number_id']??null),false,true);
            if(!vp3_call_review_line_ready_v1($line))vp3_call_review_unavailable_v1();
            return vp3_operator_app_v1($pdo,$scope,$line,$input);
        }
        $insights=in_array($mode,['insights','practice'],true);
        if($insights){
            require_once __DIR__.'/phone-operator-insights-v1.php';
            $requested=vp3_phone_workspace_id_v1($input['number_id']??null);
            if($mode==='insights'&&!isset($input['call_id'])){
                $line=vp3_phone_workspace_number_v1($pdo,$scope,$requested,false,true);
                if(!vp3_call_review_line_ready_v1($line))vp3_call_review_unavailable_v1();
                return vp3_operator_insights_overview_v1($pdo,$scope,$line);
            }
        }
        $call=null;$id=0;
        if($mode==='brief'||(in_array($mode,['preference','strategy','remove_strategy','improvement','guidance'],true)&&empty($input['call_id']))){
            $contactId=vp3_phone_workspace_id_v1($input['contact_id']??null);
            $contact=vp3_phone_contact_row_v1($pdo,$scope,$contactId);
            $peer=vp3_phone_caller_contacts_e164_v1((string)$contact['phone']);
            $number=vp3_phone_workspace_id_v1($input['number_id']??null);
        }else{
            $public=$input['call_id']??null;
            if(!is_string($public)||!preg_match('/^[a-f0-9]{32}$/D',$public))vp3_call_review_unavailable_v1();
            $q=$pdo->prepare("SELECT * FROM phone_browser_calls_v1 WHERE public_id=? AND owner_user_id=? AND conversation_id=? AND chat_agent_id=?
                AND transport_kind IN ('browser','operator_scheduled') AND owner_phone_revision=0 AND paired_profile_id IS NULL AND paired_device_id IS NULL".$lock);
            $q->execute([$public,$owner,$scope['conversation_id'],$scope['agent_id']]);$call=$q->fetch(PDO::FETCH_ASSOC);
            if(!$call||!in_array($call['state'],['answered','in-progress','completed','ended','no_answer','no-answer','busy','canceled','failed'],true))vp3_call_review_unavailable_v1();
            $id=(int)$call['id'];$number=(int)$call['phone_number_id'];$peer=$call['peer_e164'];
            $contactId=(int)(vp3_phone_caller_contacts_lookup_v1($pdo,$owner,[$peer])[$peer]['id']??0);
            if($call['transport_kind']==='operator_scheduled'){
                $q=$pdo->prepare("SELECT o.contact_id,o.reason,o.event_id,o.assignment_revision FROM phone_operator_carrier_attempts_v1 a
                    JOIN phone_operator_occurrences_v1 o ON o.owner_user_id=a.owner_user_id AND o.event_id=a.event_id AND o.start_epoch=a.start_epoch
                    WHERE a.owner_user_id=? AND a.provider_sid=? AND a.call_public_id=? AND a.state='submitted'
                    AND o.state='ended' AND o.conversation_id=? AND o.chat_agent_id=? AND o.contact_id>0");
                $q->execute([$owner,$call['provider_call_sid'],$public,$scope['conversation_id'],$scope['agent_id']]);
                $receipt=$q->fetch(PDO::FETCH_ASSOC);
                if(!$receipt||$contactId!==(int)$receipt['contact_id'])vp3_phone_workspace_error_v1('phone_review_changed',409,'Review this result in the original scheduled call history.');
                $scheduledReason=$receipt['reason'];
            }
        }
        $line=vp3_phone_workspace_number_v1($pdo,$scope,$number,false,true);
        if(!vp3_call_review_line_ready_v1($line)||!preg_match('/^\+[1-9][0-9]{7,14}$/D',$peer)||($call&&((int)$call['agent_id']!==(int)$line['agent_id']||$call['phone_e164']!==$line['phone_e164'])))vp3_call_review_unavailable_v1();
        $key=vp3_call_review_binding_v1($scope,$line,$peer,0);
        $binding=vp3_call_review_binding_v1($scope,$line,$peer,$contactId);
        if(isset($input['expected_binding'])&&$input['expected_binding']!==$binding)vp3_call_review_unavailable_v1();
        if($insights){
            if($number!==$requested||!$contactId||($input['binding']??null)!==$binding)vp3_call_review_unavailable_v1();
            return vp3_operator_insights_detail_v1($pdo,$scope,$line,$binding,$contactId,$peer,$call,$input);
        }
        if($mode==='coach')return vp3_call_coach_plan_v1($pdo,$scope,$call,$line,$binding,$contactId);
        if($mode!=='load'&&$mode!=='brief'&&($input['binding']??null)!==$binding)vp3_call_review_unavailable_v1();
        $review=vp3_call_review_read_v1($pdo,$id,$owner,$key);
        $pref=vp3_call_review_preference_v1($pdo,$owner,$binding);
        if($mode==='save'){
            $revision=vp3_call_review_version_v1($input,$review);
            $outcome=$input['outcome']??'';
            if(!in_array($outcome,['unreviewed','resolved','follow_up','unanswered'],true))vp3_call_review_unavailable_v1();
            $fields=[$contactId,vp3_phone_contact_text_v1($input['summary']??null,'a summary',3000,false,true),
                vp3_phone_contact_text_v1($input['notes']??null,'private notes',4000,false,true),
                vp3_phone_contact_text_v1($input['next_step']??null,'next steps',1000,false,true),$outcome,$revision,time(),$id,$owner,$key];
            $sql=$revision===1?'INSERT INTO phone_call_reviews_v1(contact_id,summary,notes,next_step,outcome,revision,updated_epoch,call_id,owner_user_id,binding_key) VALUES(?,?,?,?,?,?,?,?,?,?)':
                'UPDATE phone_call_reviews_v1 SET contact_id=?,summary=?,notes=?,next_step=?,outcome=?,revision=?,updated_epoch=? WHERE call_id=? AND owner_user_id=? AND binding_key=?';
            $pdo->prepare($sql)->execute($fields);
            return ['review'=>vp3_call_review_read_v1($pdo,$id,$owner,$key)];
        }
        if($mode==='preference'){
            $rev=vp3_call_review_version_v1($input,$pref);$style=$input['style']??'';
            if(!$contactId||!in_array($style,['default','warm','concise','formal'],true))vp3_call_review_unavailable_v1();
            $guidance=vp3_phone_contact_text_v1($input['guidance']??null,'instructions',600,false,true);
            $sql=$rev===1?'INSERT INTO phone_call_coaching_v1(style,guidance,revision,updated_epoch,owner_user_id,binding_key) VALUES(?,?,?,?,?,?)':
                'UPDATE phone_call_coaching_v1 SET style=?,guidance=?,revision=?,updated_epoch=? WHERE owner_user_id=? AND binding_key=?';
            $pdo->prepare($sql)->execute([$style,$guidance,$rev,time(),$owner,$binding]);
            return ['preference'=>vp3_call_review_preference_v1($pdo,$owner,$binding)];
        }
        if(in_array($mode,['task','reminder','appointment'],true))
            return ['receipt'=>vp3_call_review_action_v1($pdo,$scope,$call,$input,$mode,$binding)];
        $learning=vp3_call_learning_v1($pdo,$scope,$binding,$contactId,$peer,$line,$call,$receipt??null,$mode,$input);
        if($mode==='coach')return vp3_call_coach_plan_v1($pdo,$scope,$call,$line,$binding,$contactId);
        if($mode!=='load'&&$mode!=='brief')return ['learning'=>$learning];
        $data=['learning'=>$learning,'scheduled_reason'=>$scheduledReason??'','review'=>$review,'binding'=>$binding,'contact_id'=>$contactId,'peer'=>$peer,'preference'=>$pref];
        if($contactId){
            $data+=vp3_call_review_history_v1($pdo,$scope,$key,$contactId,$id,$binding);
            $detail=vp3_phone_contact_detail_v1($pdo,$scope,['contact_id'=>$contactId,'conversation_id'=>$scope['conversation_id'],'agent_id'=>$scope['agent_id']]);
            if($mode==='brief')$data['mail']=vp3_call_review_mail_v1($pdo,$scope,$detail['contact']['email']);
            $data['contact']=$detail['contact'];$data['agenda']=$detail['agenda'];$data['schedules']=$detail['schedules']??null;
        }
        return $data;
    });
}
