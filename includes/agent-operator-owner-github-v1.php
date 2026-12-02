<?php
declare(strict_types=1);

// An explicit owner GitHub policy is the authority for this native call source.
// A saved number, a connected phone or an unrelated Chat preference is not.
require_once __DIR__.'/agent-github-escalations-v1.php';
require_once __DIR__.'/agent-operator-dispatch-preview-v1.php';
require_once __DIR__.'/agent-operator-owner-phone-v1.php';
require_once __DIR__.'/agent-specialist-native-v1.php';

const VP3_OPERATOR_OWNER_GITHUB_PREFIX_V1='operator-owner-github:';
const VP3_OPERATOR_OWNER_GITHUB_OBJECTIVE_V1='Tell the recipient that a GitHub update is available in the owner\'s signed-in private Chat. Keep repository details and all review actions in that workspace.';
const VP3_OPERATOR_OWNER_GITHUB_OPENING_V1='A GitHub update needs your review. Please open your saved private Chat in VP3 for its current details. Repository actions stay in your signed-in workspace.';

final class VP3OperatorOwnerGitHubExceptionV1 extends RuntimeException
{
    public function __construct(public readonly string $reason)
    { parent::__construct('The GitHub call is unavailable.',409); }
}

/** Receipt-only transaction. Never use this to admit a call or new processing. */
function vp3_operator_owner_github_receipt_transaction_v1(PDO $pdo,int $owner,callable $write):mixed
{
    if($owner<1)throw new LogicException('A retained receipt owner is required.');
    $owned=!$pdo->inTransaction();if($owned)$pdo->beginTransaction();
    try{
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')
            $pdo->prepare('UPDATE users SET id=id WHERE id=?')->execute([$owner]);
        $q=$pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo));$q->execute([$owner]);
        $exists=$q->fetchColumn();$q->closeCursor();if($exists===false)throw new RuntimeException('The receipt owner no longer exists.');
        $result=$write();if($owned)$pdo->commit();return $result;
    }catch(Throwable $e){if($owned&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function vp3_operator_owner_github_reasons_v1():array
{
    return [
        'eligible'=>'Ready for the next dialing check.',
        'operator_upgrade_required'=>'Install the GitHub alerts and Operator database upgrade.',
        'owner_unavailable'=>'The owner account is unavailable.',
        'owner_phone_required'=>'Save your international phone number in Account settings.',
        'owner_phone_changed'=>'The saved owner number or calling preferences changed. Review this policy again.',
        'private_chat_required'=>'Choose an existing private Agent conversation.',
        'chat_unavailable'=>'The exact saved private Chat is unavailable.',
        'line_changed'=>'The assigned outbound line changed.',
        'policy_changed'=>'The reviewed GitHub call policy changed.',
        'source_changed'=>'The watched GitHub incident changed.',
        'source_unavailable'=>'Current GitHub evidence could not be verified.',
        'source_required'=>'A fresh GitHub check is required before dialing.',
        'source_busy'=>'Another GitHub source check is in progress.',
        'source_backoff'=>'GitHub requests are waiting for the provider retry time.',
        'source_budget'=>'This worker has reached its GitHub checking budget.',
        'source_proof_expired'=>'The pre-call GitHub verification expired.',
        'request_closed'=>'This call request is already closed.',
        'call_changed'=>'The exact native call receipt changed.',
        'carrier_changed'=>'The carrier account or callback route changed.',
        'dial_window_expired'=>'The fixed dialing window ended.',
        'call_expired'=>'The permitted conversation time ended.',
        'outside_occurrence'=>'The call is outside its saved occurrence.',
        'incident_closed'=>'This GitHub incident is already closed.',
        'acknowledged'=>'This GitHub incident was acknowledged.',
        'snoozed'=>'This GitHub incident is snoozed.',
        'below_threshold'=>'This incident is below the saved attention-call priority.',
        'trigger_disabled'=>'Calls for this kind of GitHub update are off.',
        'watch_changed'=>'The saved watch changed.',
        'awaiting_dispatch_checks'=>'Waiting for current source and dialing checks.',
        'carrier_submitting'=>'The carrier submission has been reserved.',
        'carrier_submitted'=>'The carrier accepted the call.',
        'carrier_uncertain'=>'Carrier acceptance is uncertain. This request will not be redialed automatically.',
        'carrier_blocked'=>'The call was stopped before carrier submission.',
        'dispatch_window_expired'=>'The call window ended before dialing.',
        'delivery_pending'=>'The call receipt is waiting for its saved private Chat.',
        'delivery_unavailable'=>'The saved private Chat is unavailable; the call receipt is retained.',
        'delivery_complete'=>'The call receipt was added to the saved private Chat.',
        'answer_prompted'=>'The call is waiting for agreement to recording and transcription.',
        'answer_consented'=>'The recipient agreed to the recorded conversation.',
        'answer_declined'=>'The recipient declined the conversation.',
        'answer_no_input'=>'The call ended without an answer to the consent request.',
        'answer_permission_changed'=>'Current permission changed before the conversation started.',
        'conversation_active'=>'The recorded conversation is active.',
        'conversation_completed'=>'The recipient ended the conversation.',
        'conversation_opted_out'=>'The recipient asked to stop calls to this number.',
        'conversation_silent'=>'The call ended while waiting for a spoken response.',
        'conversation_turn_limit'=>'The conversation reached its turn limit.',
        'conversation_reply_withheld'=>'The Agent stopped because the call was no longer authorized to continue.',
        'conversation_model_failed'=>'The Agent could not complete the reply.',
        'conversation_ended'=>'The call ended during the conversation.',
        'carrier_busy'=>'The recipient’s line was busy.',
        'carrier_failed'=>'The carrier could not connect the call.',
        'carrier_no_answer'=>'The call went unanswered.',
        'carrier_canceled'=>'The call was canceled.',
        'ended_before_consent'=>'The call ended before the recipient agreed.',
    ]+vp3_operator_dispatch_block_labels_v1();
}

function vp3_operator_owner_github_reason_v1(mixed $reason):string
{
    if(is_string($reason)&&isset(vp3_operator_owner_github_reasons_v1()[$reason]))return $reason;
    $map=['rate_limited'=>'source_backoff','backoff'=>'source_backoff','lease_busy'=>'source_busy',
        'budget_exhausted'=>'source_budget','watch_changed'=>'source_changed','incident_changed'=>'source_changed',
        'acknowledged'=>'source_changed','snoozed'=>'source_changed','below_threshold'=>'source_changed',
        'grant_changed'=>'access_changed','policy_disabled'=>'owner_permission'];
    $reason=is_string($reason)?($map[$reason]??$reason):'source_unavailable';
    return isset(vp3_operator_owner_github_reasons_v1()[$reason])?$reason:'source_unavailable';
}

function vp3_operator_owner_github_need_v1(bool $allowed,string $reason):void
{
    if(!$allowed)throw new VP3OperatorOwnerGitHubExceptionV1(vp3_operator_owner_github_reason_v1($reason));
}

function vp3_operator_owner_github_row_v1(PDO $pdo,int $owner,string $id,bool $lock=false):?array
{
    if($owner<1||preg_match('/\A[a-f0-9]{32}\z/D',$id)!==1)return null;
    $q=$pdo->prepare('SELECT * FROM phone_agent_github_call_requests_v1 WHERE owner_user_id=? AND id=?'.($lock?vp3_phone_workspace_lock_v1($pdo):''));
    $q->execute([$owner,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}

/** Immutable request/native identity survives revocation, watch removal and Calendar edits. */
function vp3_operator_owner_github_occurrence_id_v1(PDO $pdo,array $row):?string
{
    return vp3_operator_github_occurrence_id_v1($pdo,$row);
}

function vp3_operator_owner_github_private_agent_v1(PDO $pdo,array $user,int $agent,bool $lock=false,string $reason='private_chat_required'):void
{
    vp3_operator_owner_github_need_v1($agent>=0,$reason);if($agent===0)return;
    $q=$pdo->prepare('SELECT * FROM user_agents WHERE owner_user_id=? AND id=?'.($lock?vp3_phone_workspace_lock_v1($pdo):''));
    $q->execute([(int)$user['id'],$agent]);$a=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    vp3_operator_owner_github_need_v1($a!==false&&!empty($a['is_active'])&&empty($a['is_profile_agent'])&&empty($a['retired_at']),$reason);
    if(($a['agent_role']??'')==='platform_admin'){
        require_once __DIR__.'/admin-agent-v1.php';$admin=vp3_admin_agent_find_v1($pdo,$user);
        vp3_operator_owner_github_need_v1($admin!==null&&(int)$admin['id']===$agent&&has_permission('admin.access',$user,true),$reason);
    }
}

function vp3_operator_owner_github_private_scope_v1(PDO $pdo,array $actor,int $agent,int $conversation,bool $lock=false):array
{
    $owner=(int)($actor['id']??0);$suffix=$lock?vp3_phone_workspace_lock_v1($pdo):'';
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?'.$suffix);$q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    vp3_operator_owner_github_need_v1($user!==false&&!empty($user['is_active'])
        &&has_permission('account.access',$user,true)&&has_permission('chat.access',$user,true)
        &&(!function_exists('vp3_participant_scope_v1')||vp3_participant_scope_v1()===null),'owner_unavailable');
    vp3_operator_owner_github_need_v1($agent>=0&&$conversation>0,'private_chat_required');
    vp3_operator_owner_github_private_agent_v1($pdo,$user,$agent,$lock);
    $q=$pdo->prepare('SELECT * FROM chat_conversations WHERE id=? AND user_id=?'.$suffix);$q->execute([$conversation,$owner]);$chat=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    vp3_operator_owner_github_need_v1($chat!==false&&($agent===0?$chat['user_agent_id']===null:(int)$chat['user_agent_id']===$agent)
        &&empty($chat['team_workspace_id'])&&empty($chat['is_shared']),'chat_unavailable');
    return ['user'=>$user,'owner_user_id'=>$owner,'agent_id'=>$agent,'conversation_id'=>$conversation];
}

/** Local, sessionless verification of a specifically reviewed owner/Agent/route binding. */
function vp3_operator_owner_github_binding_v1(PDO $pdo,array $actor,array $selection,int $now,bool $lock=false):array
{
    $failure=['ready'=>false,'reason'=>'source_unavailable','binding_revision'=>'','binding'=>[],'limits'=>[],
        'public'=>['ready'=>false,'reason'=>'source_unavailable','binding_revision'=>'']];
    try{
        vp3_operator_owner_github_need_v1(VP3OperatorOwnerPhoneV1::ready($pdo)&&vp3_operator_schedule_assignment_ready_v1($pdo)
            &&vp3_phone_recording_schema_ready_v1($pdo)&&vp3_operator_calendar_ready_v1($pdo),'operator_upgrade_required');
        $agent=vp3_phone_workspace_id_v1($selection['selected_agent_id']??null,true);
        $conversation=vp3_phone_workspace_id_v1($selection['conversation_id']??null);
        $number=vp3_phone_workspace_id_v1($selection['number_id']??null);
        $scope=vp3_operator_owner_github_private_scope_v1($pdo,$actor,$agent,$conversation,$lock);
        // Keep the current locked user; generic Phone guards may read an older transaction snapshot.
        vp3_phone_workspace_scope_v1($pdo,$scope['user'],['agent_id'=>$agent,'conversation_id'=>$conversation]);
        $owner=$scope['owner_user_id'];$suffix=$lock?vp3_phone_workspace_lock_v1($pdo):'';
        $q=$pdo->prepare('SELECT * FROM phone_operator_owner_preferences_v1 WHERE owner_user_id=?'.$suffix);$q->execute([$owner]);$preferences=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        vp3_operator_owner_github_need_v1($preferences!==false&&(int)$preferences['phone_revision']>0
            &&preg_match('/\A\+[1-9][0-9]{7,14}\z/D',(string)$preferences['phone_e164'])===1,'owner_phone_required');
        $limits=[];foreach(vp3_operator_auto_call_defaults_v1() as $key=>$default)
            $limits[$key]=is_int($default)?(int)$preferences[$key]:(string)$preferences[$key];
        $limits=vp3_operator_auto_call_settings_v1($limits);
        $line=vp3_phone_workspace_number_v1($pdo,$scope,$number,true,$lock);
        vp3_operator_owner_github_private_agent_v1($pdo,$scope['user'],(int)$line['agent_id'],$lock,'line_changed');
        $q=$pdo->prepare('SELECT browser_enabled,recording_enabled FROM phone_browser_numbers_v1 WHERE phone_number_id=? AND owner_user_id=? AND agent_id=?'.$suffix);
        $q->execute([$number,$owner,(int)$line['agent_id']]);$route=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        $q=$pdo->prepare('SELECT * FROM phone_recording_policies_v1 WHERE owner_user_id=? AND agent_id=?'.$suffix);
        $q->execute([$owner,(int)$line['agent_id']]);$recording=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        vp3_operator_owner_github_need_v1($route!==false&&!empty($route['browser_enabled'])&&!empty($route['recording_enabled'])
            &&$recording!==false&&!empty($recording['enabled'])&&!empty($recording['retain_audio'])&&!empty($recording['transcribe'])
            &&has_permission('artist_listening.access',$scope['user'],true)
            &&subscription_has_entitlement($scope['user'],'main_ai.access',true)
            &&!empty(vp3_phone_package_v100($pdo,$owner,true)['voice'])
            &&vp3_operator_auto_call_prerequisites_v1($pdo,$scope,$line)==='','route_or_recording_changed');
        foreach(['operator','github'] as $specialist){
            $access=vp3_specialist_management_access_v1($pdo,$scope['user'],$specialist,true);
            vp3_operator_owner_github_need_v1(!empty($access['allowed']),'specialist_unavailable');
        }
        $destination=(string)$preferences['phone_e164'];
        vp3_operator_owner_github_need_v1($destination!==$line['phone_e164'],'owner_phone_required');
        vp3_operator_owner_github_need_v1(!vp3_operator_recipient_opted_out_v1($pdo,$owner,hash('sha256',$destination),$lock),'recipient_opted_out');
        $binding=['selected_agent_id'=>$agent,'conversation_id'=>$conversation,'number_id'=>$number,
            'phone_revision'=>(int)$preferences['phone_revision'],'preferences_revision'=>(int)$preferences['revision'],
            'destination_hash'=>hash('sha256',$destination),'line_binding'=>hash('sha256',$line['provider_sid'].'|'.$line['phone_e164'].'|'.(int)$line['agent_id']),
            'owner_fingerprint'=>hash('sha256',$owner.':'.(string)$scope['user']['password_hash'])];
        $revision=hash('sha256',json_encode([$owner,$binding,$limits,(int)$recording['revision'],(int)$line['agent_id']],JSON_THROW_ON_ERROR));
        $public=['ready'=>true,'reason'=>'eligible','binding_revision'=>$revision,'selected_agent_id'=>$agent,
            'conversation_id'=>$conversation,'number_id'=>$number,'masked_destination'=>'Ending in '.substr($destination,-4),
            'assigned_line_label'=>(string)$line['phone_e164'],'limits'=>$limits];
        return ['ready'=>true,'reason'=>'eligible','binding_revision'=>$revision,'binding'=>$binding,'limits'=>$limits,'public'=>$public,
            'scope'=>$scope,'preferences'=>$preferences,'line'=>$line];
    }catch(VP3OperatorOwnerGitHubExceptionV1 $e){$reason=$e->reason;}
    catch(VP3PhoneWorkspaceException){$reason='route_or_recording_changed';}
    catch(Throwable){$reason='source_unavailable';}
    $failure['reason']=$reason;$failure['public']['reason']=$reason;return $failure;
}

/** Bounded choices, never an automatically selected or newly created conversation. */
function vp3_operator_owner_github_choices_v1(PDO $pdo,array $actor):array
{
    $out=['ready'=>false,'reason'=>'private_chat_required','agents'=>[],'conversations'=>[],'numbers'=>[],'preferences'=>[]];
    try{
        $user=vp3_github_user_v1($pdo,$actor);$owner=(int)$user['id'];
        vp3_operator_owner_github_need_v1(has_permission('chat.access',$user,true),'owner_unavailable');
        $q=$pdo->prepare('SELECT * FROM user_agents WHERE owner_user_id=? AND is_active=1 ORDER BY id LIMIT 50');$q->execute([$owner]);$agents=[0=>['id'=>0,'name'=>'Main Agent']];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $a){
            if(!empty($a['is_profile_agent'])||!empty($a['retired_at']))continue;
            if(($a['agent_role']??'')==='platform_admin'){
                require_once __DIR__.'/admin-agent-v1.php';
                try{$admin=vp3_admin_agent_find_v1($pdo,$user);if(!$admin||(int)$admin['id']!==(int)$a['id'])continue;}catch(Throwable){continue;}
            }
            $agents[(int)$a['id']]=['id'=>(int)$a['id'],'name'=>mb_substr((string)$a['display_name'],0,120)];
        }
        $q=$pdo->prepare('SELECT * FROM chat_conversations WHERE user_id=? ORDER BY updated_at DESC,id DESC LIMIT 50');$q->execute([$owner]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $c){
            $id=$c['user_agent_id']===null?0:(int)$c['user_agent_id'];
            if(!isset($agents[$id])||!empty($c['team_workspace_id'])||!empty($c['is_shared']))continue;
            $out['conversations'][]=['id'=>(int)$c['id'],'agent_id'=>$id,'title'=>mb_substr((string)($c['title']??'Private Chat'),0,120)];
        }
        $scope=vp3_phone_workspace_scope_v1($pdo,$user);
        foreach(vp3_phone_workspace_numbers_v1($pdo,$scope) as $line){
            if(isset($agents[(int)$line['agent_id']]))$out['numbers'][]=['id'=>$line['id'],'agent_id'=>$line['agent_id'],'label'=>$line['phone_e164'].' · '.$agents[$line['agent_id']]['name']];
        }
        $out['agents']=array_slice(array_values($agents),0,50);$out['numbers']=array_slice($out['numbers'],0,50);
        $allowed=array_column($out['agents'],'id');
        $out['conversations']=array_values(array_filter($out['conversations'],static fn(array $c):bool=>in_array($c['agent_id'],$allowed,true)));
        $out['numbers']=array_values(array_filter($out['numbers'],static fn(array $n):bool=>in_array($n['agent_id'],$allowed,true)));
        vp3_operator_owner_github_need_v1(VP3OperatorOwnerPhoneV1::ready($pdo),'operator_upgrade_required');
        $q=$pdo->prepare('SELECT * FROM phone_operator_owner_preferences_v1 WHERE owner_user_id=?');$q->execute([$owner]);$p=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        vp3_operator_owner_github_need_v1($p!==false&&(int)$p['phone_revision']>0&&(string)$p['phone_e164']!=='','owner_phone_required');
        $out['preferences']=['masked_destination'=>'Ending in '.substr((string)$p['phone_e164'],-4),'phone_revision'=>(int)$p['phone_revision'],'preferences_revision'=>(int)$p['revision']];
        foreach(vp3_operator_auto_call_defaults_v1() as $key=>$default)$out['preferences'][$key]=is_int($default)?(int)$p[$key]:(string)$p[$key];
        $out['ready']=(bool)$out['conversations']&&(bool)$out['numbers'];$out['reason']=$out['ready']?'eligible':'private_chat_required';
    }catch(VP3OperatorOwnerGitHubExceptionV1 $e){$out['reason']=$e->reason;}
    catch(Throwable){$out['reason']='route_or_recording_changed';}
    return $out;
}

function vp3_operator_owner_github_context_v1(PDO $pdo,array $source,int $now,bool $lock=false):array
{
    vp3_operator_owner_github_need_v1(!empty($source['eligible']),vp3_operator_owner_github_reason_v1($source['reason']??null));
    $policy=$source['policy'];$owner=(int)$policy['owner_user_id'];
    $binding=vp3_operator_owner_github_binding_v1($pdo,['id'=>$owner],$policy,$now,$lock);
    vp3_operator_owner_github_need_v1($binding['ready'],$binding['reason']);
    foreach($binding['binding'] as $key=>$value)
        vp3_operator_owner_github_need_v1(array_key_exists($key,$policy)&&(string)$policy[$key]===(string)$value,
            in_array($key,['phone_revision','preferences_revision','destination_hash'],true)?'owner_phone_changed':'policy_changed');
    $binding['policy']=$policy;$binding['source']=$source;
    $binding['authority_hash']=hash('sha256',json_encode([$policy['revision'],$source['watch']['revision'],
        $source['incident']['work_key'],$source['source']['grant_stamp'],$binding['binding_revision']],JSON_THROW_ON_ERROR));
    return $binding;
}

function vp3_operator_owner_github_gates_v1(PDO $pdo,array $context,int $now,int $seconds,?array $request=null,?string $sid=null,?array $exclude=null):string
{
    if($seconds<1)return 'outside_occurrence';
    $settings=$context['limits'];$settings['max_duration_seconds']=$seconds;
    if(!vp3_operator_admission_window_v1($settings,$now))return 'calling_window';
    $history=vp3_operator_admission_history_v1($pdo,$context['scope'],['contact'=>['destination_e164'=>$context['preferences']['phone_e164']]],$settings,$now,$sid,$exclude,true);
    if(!$history['within_limit']||!$history['gap_ok'])return 'call_frequency';
    if(!vp3_operator_admission_idle_v1($pdo,(int)$context['scope']['owner_user_id'],$now,$sid,$exclude,true))return 'phone_busy';
    $assigned=$request?['id'=>(int)$request['event_id'],'start'=>(int)$request['start_epoch'],'end'=>(int)$request['end_epoch']]:null;
    $ranges=vp3_operator_calendar_conflicts_v1($pdo,$context['scope'],$now,$now+$seconds,$assigned,true);
    return vp3_operator_calendar_slot_free_v1($now,$seconds,$ranges)?'eligible':'calendar_conflict';
}

function vp3_operator_owner_github_readiness_v1(PDO $pdo,array $source,int $now):array
{
    try{
        $context=vp3_operator_owner_github_context_v1($pdo,$source,$now,$pdo->inTransaction());
        $reason=vp3_operator_owner_github_gates_v1($pdo,$context,$now,(int)$context['limits']['max_duration_seconds']);
    }catch(VP3OperatorOwnerGitHubExceptionV1 $e){$reason=$e->reason;}
    catch(Throwable){$reason='source_unavailable';}
    return ['state'=>$reason==='eligible'?'ready':(vp3_operator_owner_github_retryable_v1($reason)?'deferred':'blocked'),
        'reason'=>$reason,'checked_epoch'=>$now,'next_eligible_epoch'=>null];
}

function vp3_operator_owner_github_retryable_v1(string $reason):bool
{
    return in_array($reason,['calling_window','call_frequency','phone_busy','calendar_conflict','source_busy','source_backoff',
        'source_unavailable','source_budget','source_required','source_proof_expired','carrier_unavailable'],true);
}

/** Create one native occurrence only when a complete current call slot is available. */
function vp3_operator_owner_github_prepare_v1(PDO $pdo,array $source,int $now):array
{
    if($pdo->inTransaction())throw new LogicException('Prepare GitHub calls outside a transaction.');
    $owner=(int)($source['policy']['owner_user_id']??0);$incident=(string)($source['incident']['id']??'');
    try{
        vp3_operator_owner_github_need_v1($owner>0&&preg_match('/\A[a-f0-9]{32}\z/D',$incident)===1,'source_changed');
        return section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$source,$incident,$now):array{
            $fresh=vp3_github_escalation_source_v1($pdo,$owner,$incident,$now,true);
            $context=vp3_operator_owner_github_context_v1($pdo,$fresh,$now,true);
            foreach(['policy','incident'] as $part)
                vp3_operator_owner_github_need_v1(hash_equals((string)$source[$part]['revision'],(string)$fresh[$part]['revision']),'source_changed');
            $work=(string)$fresh['incident']['work_key'];
            $q=$pdo->prepare('SELECT id,state,reason FROM phone_agent_github_call_requests_v1 WHERE owner_user_id=? AND work_key=?'.vp3_phone_workspace_lock_v1($pdo));
            $q->execute([$owner,$work]);$prior=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if($prior)return ['state'=>$prior['state'],'reason'=>$prior['reason'],'request_id'=>$prior['id']];
            $seconds=(int)$context['limits']['max_duration_seconds'];
            $reason=vp3_operator_owner_github_gates_v1($pdo,$context,$now,$seconds);
            vp3_operator_owner_github_need_v1($reason==='eligible',$reason);
            // Leave up to five minutes to start; every possible start still fits the saved hours.
            $low=$now;$high=$now+300;$limits=$context['limits'];$limits['max_duration_seconds']=$seconds;
            while($low<$high){$mid=intdiv($low+$high+1,2);if(vp3_operator_admission_window_v1($limits,$mid-1))$low=$mid;else $high=$mid-1;}
            $deadline=$low;
            foreach(vp3_operator_calendar_conflicts_v1($pdo,$context['scope'],$now,$deadline+$seconds,null,true) as [$from,$to])
                if($from>$now)$deadline=min($deadline,$from-$seconds);
            vp3_operator_owner_github_need_v1($deadline>$now,'calling_window');
            $end=$deadline+$seconds;$id=bin2hex(random_bytes(16));$policy=$fresh['policy'];$watch=$fresh['watch'];
            $row=['id'=>$id,'owner_user_id'=>$owner,'watch_id'=>$watch['id'],'incident_id'=>$incident,'work_key'=>$work,
                'revision'=>bin2hex(random_bytes(16)),'policy_revision'=>$policy['revision'],'incident_revision'=>$fresh['incident']['revision'],
                'watch_revision'=>$watch['revision'],'grant_stamp'=>$fresh['source']['grant_stamp'],'head_sha'=>$fresh['source']['head_sha'],
                'source_revision'=>$fresh['source']['evidence_revision'],'authority_hash'=>$context['authority_hash']]+$context['binding']+
                ['event_id'=>0,'start_epoch'=>$now,'dial_deadline_epoch'=>$deadline,'end_epoch'=>$end,'max_duration_seconds'=>$seconds,
                'call_expires_epoch'=>0,'state'=>'prepared','reason'=>'awaiting_dispatch_checks','retry_until'=>0,
                'call_chat_notice_state'=>'','call_chat_state'=>'pending','call_chat_message_id'=>null,'call_chat_notice_epoch'=>0,
                'call_chat_next_epoch'=>0,'call_chat_reason'=>'delivery_pending','created_epoch'=>$now,'updated_epoch'=>$now];
            $columns=array_keys($row);$pdo->prepare('INSERT INTO phone_agent_github_call_requests_v1('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')')->execute(array_values($row));
            $event=user_calendar_create_event_locked_v1300($pdo,$context['scope']['user'],['title'=>'GitHub update phone call',
                'description'=>VP3_OPERATOR_OWNER_GITHUB_OBJECTIVE_V1,'start_at_utc'=>gmdate('Y-m-d H:i:s',$now),
                'end_at_utc'=>gmdate('Y-m-d H:i:s',$end),'timezone'=>$limits['timezone']],
                'agent',(int)$context['line']['agent_id'],VP3_OPERATOR_OWNER_GITHUB_PREFIX_V1.$id);
            $eventId=(int)$event['id'];
            vp3_specialist_native_job_v1($pdo,$context['scope']['user'],'operator',true,'operator-occurrence',$eventId.':'.$now,true);
            $pdo->prepare('UPDATE phone_agent_github_call_requests_v1 SET event_id=? WHERE owner_user_id=? AND id=?')->execute([$eventId,$owner,$id]);
            $pdo->prepare('INSERT INTO phone_operator_scheduled_assignments_v1(owner_user_id,event_id,contact_id,agent_id,number_id,conversation_id,chat_agent_id,event_revision,destination_hash,line_binding,enabled,revision,next_due_epoch)
                VALUES(?,?,0,?,?,?,?,?,?,?,1,1,0)')->execute([$owner,$eventId,(int)$context['line']['agent_id'],(int)$policy['number_id'],
                    (int)$policy['conversation_id'],(int)$policy['selected_agent_id'],section12_revision($event),$policy['destination_hash'],$policy['line_binding']]);
            $pdo->prepare("INSERT INTO phone_operator_occurrences_v1(owner_user_id,event_id,start_epoch,end_epoch,assignment_revision,state,reason,observed_epoch,contact_id,conversation_id,chat_agent_id)
                VALUES(?,?,?,?,1,'prepared','awaiting_dispatch_checks',?,0,?,?)")
                ->execute([$owner,$eventId,$now,$end,$now,(int)$policy['conversation_id'],(int)$policy['selected_agent_id']]);
            return ['state'=>'prepared','reason'=>'awaiting_dispatch_checks','request_id'=>$id];
        });
    }catch(VP3OperatorOwnerGitHubExceptionV1 $e){return ['state'=>vp3_operator_owner_github_retryable_v1($e->reason)?'deferred':'blocked','reason'=>$e->reason,'request_id'=>null];}
}

/** Bounded preparation only. Native dispatch is the sole carrier loop. */
function vp3_github_owner_call_sweep_v1(PDO $pdo,int $now,int $limit=10):array
{
    $counts=['prepared'=>0,'deferred'=>0,'blocked'=>0,'errors'=>0];
    if(!vp3_github_escalations_ready_v1($pdo))return $counts;
    $q=$pdo->prepare("SELECT i.owner_user_id,i.id FROM agent_github_incidents_v1 i
        JOIN agent_github_escalation_policies_v1 p ON p.owner_user_id=i.owner_user_id AND p.watch_id=i.watch_id AND p.enabled=1
        WHERE i.state='open' AND i.acknowledged_epoch=0 AND i.snooze_until<=?
        AND NOT EXISTS(SELECT 1 FROM phone_agent_github_call_requests_v1 r WHERE r.owner_user_id=i.owner_user_id AND r.work_key=i.work_key)
        ORDER BY i.priority DESC,i.first_observed_epoch,i.id LIMIT ".max(1,min(25,$limit)));
    $q->execute([$now]);$candidates=$q->fetchAll(PDO::FETCH_ASSOC);$started=microtime(true);
    foreach($candidates as $item){
        if(microtime(true)-$started>5)break;
        try{
            $source=vp3_github_escalation_source_v1($pdo,(int)$item['owner_user_id'],$item['id'],$now);
            $result=vp3_operator_owner_github_prepare_v1($pdo,$source,$now);
            $counts[in_array($result['state'],['prepared','deferred'],true)?$result['state']:'blocked']++;
        }catch(Throwable){$counts['errors']++;}
    }
    return $counts;
}

function vp3_operator_owner_github_calls_state_v1(PDO $pdo,array $actor):array
{
    $user=vp3_github_user_v1($pdo,$actor);$out=['available'=>vp3_github_escalations_ready_v1($pdo),'calls'=>[]];
    if(!$out['available'])return $out;
    $q=$pdo->prepare('SELECT id,watch_id,incident_id,state,reason,created_epoch,updated_epoch,dial_deadline_epoch,call_expires_epoch,call_chat_state,call_chat_message_id,call_chat_reason FROM phone_agent_github_call_requests_v1 WHERE owner_user_id=? ORDER BY created_epoch DESC,id DESC LIMIT 50');
    $q->execute([(int)$user['id']]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        foreach(['created_epoch','updated_epoch','dial_deadline_epoch','call_expires_epoch'] as $key)$row[$key]=(int)$row[$key];
        $row['reason']=vp3_operator_owner_github_reason_v1($row['reason']);
        $row['call_chat_reason']=vp3_operator_owner_github_reason_v1($row['call_chat_reason']);
        $row['call_chat_message_id']=$row['call_chat_message_id']===null?null:(int)$row['call_chat_message_id'];$out['calls'][]=$row;
    }
    return $out;
}

function vp3_operator_owner_github_request_current_v1(array $request,array $source,array $context):void
{
    $matches=['policy_revision'=>$source['policy']['revision'],'incident_revision'=>$source['incident']['revision'],
        'watch_revision'=>$source['watch']['revision'],'grant_stamp'=>$source['source']['grant_stamp'],
        'head_sha'=>$source['source']['head_sha'],'work_key'=>$source['incident']['work_key'],'authority_hash'=>$context['authority_hash']];
    foreach($matches as $key=>$value)
        vp3_operator_owner_github_need_v1(is_string($request[$key]??null)&&hash_equals($request[$key],(string)$value),
            in_array($key,['authority_hash','policy_revision'],true)?'policy_changed':'source_changed');
}

function vp3_operator_owner_github_proof_v1(array $row,array $source,array $proof,int $now):void
{
    vp3_operator_owner_github_need_v1((int)($proof['verified_epoch']??0)>0&&(int)$proof['verified_epoch']<=$now
        &&(int)($proof['expires_epoch']??0)===(int)$proof['verified_epoch']+30&&$now<(int)$proof['expires_epoch'],'source_proof_expired');
    $expected=['request_id'=>$row['id'],'request_revision'=>$row['revision'],'watch_id'=>$row['watch_id'],
        'watch_revision'=>$row['watch_revision'],'policy_revision'=>$row['policy_revision'],'incident_revision'=>$row['incident_revision'],
        'authority_hash'=>$row['authority_hash'],'grant_stamp'=>$row['grant_stamp'],'head_sha'=>$row['head_sha'],
        'evidence_revision'=>$row['source_revision']];
    foreach($expected as $key=>$value)
        vp3_operator_owner_github_need_v1(is_string($proof[$key]??null)&&hash_equals((string)$value,$proof[$key]),'source_changed');
    vp3_operator_owner_github_need_v1((int)($proof['owner_user_id']??0)===(int)$row['owner_user_id']
        &&(int)($proof['repository_id']??0)===(int)$source['source']['repository_id']
        &&(int)($proof['installation_id']??0)===(int)$source['source']['installation_id']
        &&(int)($proof['watch_generation']??-1)===(int)$source['watch']['wake_generation']
        &&hash_equals((string)$source['source']['evidence_revision'],(string)$row['source_revision'])
        &&(int)$source['source']['verified_epoch']>=(int)$proof['verified_epoch'],'source_changed');
}

/** Local-only plans are suitable for preview. Carrier admission additionally requires a fresh proof. */
function vp3_operator_owner_github_plan_v1(PDO $pdo,array $occurrence,int $now,?string $answeredSid=null,?array $proof=null):?array
{
    $id=vp3_operator_owner_github_occurrence_id_v1($pdo,$occurrence);if($id===null)return null;
    try{
        $owner=(int)$occurrence['owner_user_id'];$lock=$pdo->inTransaction();$suffix=$lock?vp3_phone_workspace_lock_v1($pdo):'';
        vp3_operator_owner_github_need_v1(vp3_github_escalations_ready_v1($pdo),'operator_upgrade_required');
        $r=vp3_operator_owner_github_row_v1($pdo,$owner,$id,$lock);
        vp3_operator_owner_github_need_v1($r!==null&&(int)$r['event_id']===(int)$occurrence['event_id']
            &&(int)$r['start_epoch']===(int)$occurrence['start_epoch']&&(int)$r['end_epoch']===(int)$occurrence['end_epoch']
            &&(int)$occurrence['contact_id']===0&&(int)$r['conversation_id']===(int)$occurrence['conversation_id']
            &&(int)$r['selected_agent_id']===(int)$occurrence['chat_agent_id'],'call_changed');
        vp3_operator_owner_github_need_v1(in_array($r['state'],['prepared','submitting','submitted'],true)
            &&$r['state']===$occurrence['state'],'request_closed');
        $submitted=$r['state']==='submitted';$submitting=$r['state']==='submitting';
        vp3_operator_owner_github_need_v1($now>=(int)$r['start_epoch'],'outside_occurrence');
        vp3_operator_owner_github_need_v1($submitted?$now<(int)$r['call_expires_epoch']:$now<(int)$r['dial_deadline_epoch'],
            $submitted?'call_expired':'dial_window_expired');
        if(!$submitted)vp3_operator_owner_github_need_v1((int)$r['retry_until']<=$now,'source_backoff');
        $q=$pdo->prepare('SELECT * FROM user_calendar_events WHERE owner_user_id=? AND id=?'.$suffix);
        $q->execute([$owner,(int)$r['event_id']]);$event=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        $q=$pdo->prepare('SELECT * FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=? AND event_id=?'.$suffix);
        $q->execute([$owner,(int)$r['event_id']]);$assignment=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        vp3_operator_owner_github_need_v1($event!==false&&$event['status']==='active'&&$event['source']==='agent'
            &&$event['source_reference']===VP3_OPERATOR_OWNER_GITHUB_PREFIX_V1.$r['id']&&$assignment!==false&&!empty($assignment['enabled'])
            &&(int)$assignment['revision']===(int)$occurrence['assignment_revision']&&(int)$assignment['contact_id']===0
            &&hash_equals((string)$assignment['event_revision'],section12_revision($event))
            &&(int)$assignment['conversation_id']===(int)$r['conversation_id']&&(int)$assignment['chat_agent_id']===(int)$r['selected_agent_id']
            &&(int)$assignment['number_id']===(int)$r['number_id']&&hash_equals($assignment['line_binding'],$r['line_binding'])
            &&hash_equals($assignment['destination_hash'],$r['destination_hash']),'assignment_changed');
        $exclude=null;
        if($submitted||$submitting){
            $q=$pdo->prepare('SELECT * FROM phone_operator_carrier_attempts_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?'.$suffix);
            $q->execute([$owner,(int)$r['event_id'],(int)$r['start_epoch']]);$attempt=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            vp3_operator_owner_github_need_v1($attempt!==false&&$attempt['state']===$r['state'],'call_changed');
            if($submitted)vp3_operator_owner_github_need_v1(is_string($answeredSid)&&is_string($attempt['provider_sid'])&&hash_equals($attempt['provider_sid'],$answeredSid),'call_changed');
            else{
                vp3_operator_owner_github_need_v1($proof!==null&&$attempt['provider_sid']===null,'call_changed');
                $exclude=[$owner,(int)$r['event_id'],(int)$r['start_epoch']];
            }
        }elseif($answeredSid!==null)return ['reason'=>'call_changed'];
        $source=vp3_github_escalation_source_v1($pdo,$owner,$r['incident_id'],$now,$lock);
        $context=vp3_operator_owner_github_context_v1($pdo,$source,$now,$lock);
        vp3_operator_owner_github_request_current_v1($r,$source,$context);
        if($submitted)vp3_operator_owner_github_need_v1((int)$source['source']['verified_epoch']>$now-30,'source_required');
        if($proof!==null)vp3_operator_owner_github_proof_v1($r,$source,$proof,$now);
        $seconds=$submitted?min((int)$r['max_duration_seconds'],(int)$r['call_expires_epoch']-$now):(int)$r['max_duration_seconds'];
        vp3_operator_owner_github_need_v1($seconds>0&&$seconds<=(int)$context['limits']['max_duration_seconds']
            &&$now+$seconds<=(int)$r['end_epoch'],'call_expired');
        vp3_operator_owner_github_need_v1((int)$assignment['agent_id']===(int)$context['line']['agent_id'],'line_changed');
        $reason=vp3_operator_owner_github_gates_v1($pdo,$context,$now,$seconds,$r,$answeredSid,$exclude);
        vp3_operator_owner_github_need_v1($reason==='eligible',$reason);
        vp3_specialist_native_job_v1($pdo,$context['scope']['user'],'operator',true,'operator-occurrence',$r['event_id'].':'.$r['start_epoch']);
        return ['reason'=>'eligible','fields'=>['From'=>$context['line']['phone_e164'],'To'=>$context['preferences']['phone_e164'],'TimeLimit'=>$seconds],
            'owner_user_id'=>$owner,'contact_id'=>0,'agent_id'=>(int)$context['line']['agent_id'],'number_id'=>(int)$r['number_id'],
            'conversation_id'=>(int)$r['conversation_id'],'chat_agent_id'=>(int)$r['selected_agent_id'],
            'objectives'=>VP3_OPERATOR_OWNER_GITHUB_OBJECTIVE_V1,'opening'=>VP3_OPERATOR_OWNER_GITHUB_OPENING_V1,
            'owner_github_request_id'=>$r['id'],'owner_github_incident_id'=>$r['incident_id'],
            'owner_github_authority_hash'=>$r['authority_hash'],'owner_github_source_revision'=>$r['source_revision'],
            'owner_github_proof'=>$proof,'dial_deadline_epoch'=>(int)$r['dial_deadline_epoch'],'call_expires_epoch'=>(int)$r['call_expires_epoch']];
    }catch(VP3OperatorOwnerGitHubExceptionV1 $e){return ['reason'=>$e->reason];}
    catch(VP3PhoneWorkspaceException){return ['reason'=>'access_changed'];}
    catch(Throwable){return ['reason'=>'source_unavailable'];}
}

/** No native claim is created for a source or dialing blocker. */
function vp3_operator_owner_github_hold_v1(PDO $pdo,array $occurrence,string $reason,int $now,int $retryUntil=0):void
{
    $owner=(int)$occurrence['owner_user_id'];$reason=vp3_operator_owner_github_reason_v1($reason);
    vp3_operator_owner_github_receipt_transaction_v1($pdo,$owner,static function()use($pdo,$occurrence,$owner,$reason,$now,$retryUntil):void{
        $id=vp3_operator_owner_github_occurrence_id_v1($pdo,$occurrence);if($id===null)return;
        $r=vp3_operator_owner_github_row_v1($pdo,$owner,$id,true);if(!$r||$r['state']!=='prepared')return;
        $key=[$owner,(int)$r['event_id'],(int)$r['start_epoch']];
        $q=$pdo->prepare('SELECT 1 FROM phone_operator_carrier_attempts_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?');$q->execute($key);
        if($q->fetchColumn())return;
        if($now>=(int)$r['dial_deadline_epoch']){
            $labels=implode(',',array_map([$pdo,'quote'],array_keys(vp3_operator_dispatch_block_labels_v1())));
            $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET state='missed',reason=CASE WHEN reason IN ($labels) THEN reason ELSE 'dispatch_window_expired' END,observed_epoch=? WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='prepared'")
                ->execute([$now,...$key]);
        }else{
            $state=vp3_operator_owner_github_retryable_v1($reason)?'prepared':'blocked';
            $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET state=?,reason=?,observed_epoch=? WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='prepared'")
                ->execute([$state,$reason,$now,...$key]);
            $pdo->prepare('UPDATE phone_agent_github_call_requests_v1 SET retry_until=? WHERE owner_user_id=? AND id=?')
                ->execute([$state==='prepared'?max($now+5,$retryUntil):0,$owner,$id]);
        }
        vp3_operator_owner_github_sync_v1($pdo,$key[0],$key[1],$key[2],$now);
    });
}

/** Fresh GitHub HTTP occurs before the carrier reservation and outside every DB lock. */
function vp3_operator_owner_github_preflight_v1(PDO $pdo,array $occurrence,?int $clock=null,?callable $http=null,?float $deadline=null):array
{
    if($pdo->inTransaction())throw new LogicException('GitHub preflight requires a committed source boundary.');
    $started=microtime(true);$now=$clock??time();$owner=(int)$occurrence['owner_user_id'];$retry=0;
    try{
        $id=vp3_operator_owner_github_occurrence_id_v1($pdo,$occurrence);
        vp3_operator_owner_github_need_v1($id!==null,'source_changed');
        $r=vp3_operator_owner_github_row_v1($pdo,$owner,$id);
        vp3_operator_owner_github_need_v1($r!==null&&$r['state']==='prepared','request_closed');
        $retry=(int)$r['retry_until'];
        $plan=vp3_operator_owner_github_plan_v1($pdo,$occurrence,$now);
        $reason=$plan['reason']??'source_changed';
        vp3_operator_owner_github_need_v1(in_array($reason,['eligible','source_required','source_unavailable'],true),$reason);
        if($deadline!==null)vp3_operator_owner_github_need_v1(microtime(true)<$deadline,'source_budget');
        $fresh=vp3_github_watch_refresh_v1($pdo,$owner,$r['watch_id'],$r['watch_revision'],$r['grant_stamp'],$http,$now,$deadline);
        $retry=(int)($fresh['retry_until']??0);$done=$clock===null?time():$clock+(int)(microtime(true)-$started);
        vp3_operator_owner_github_need_v1(($fresh['status']??'')==='verified'&&is_array($fresh['observation']??null),
            vp3_operator_owner_github_reason_v1($fresh['reason']??null));
        $proof=section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$r,$fresh,$done):array{
            $current=vp3_operator_owner_github_row_v1($pdo,$owner,$r['id'],true);
            vp3_operator_owner_github_need_v1($current!==null&&$current['state']==='prepared'
                &&hash_equals($current['revision'],$r['revision']),'call_changed');
            vp3_operator_owner_github_need_v1($done<(int)$current['dial_deadline_epoch'],'dial_window_expired');
            $source=vp3_github_escalation_source_v1($pdo,$owner,$r['incident_id'],$done,true,$fresh['observation']);
            $context=vp3_operator_owner_github_context_v1($pdo,$source,$done,true);
            vp3_operator_owner_github_request_current_v1($current,$source,$context);
            $observation=$fresh['observation'];
            vp3_operator_owner_github_need_v1((int)$observation['watch_generation']===(int)$source['watch']['wake_generation'],'source_required');
            $revision=bin2hex(random_bytes(16));$evidence=(string)$observation['evidence_revision'];
            $pdo->prepare("UPDATE phone_agent_github_call_requests_v1 SET source_revision=?,revision=?,retry_until=0,updated_epoch=? WHERE owner_user_id=? AND id=? AND state='prepared' AND revision=?")
                ->execute([$evidence,$revision,$done,$owner,$current['id'],$current['revision']]);
            return ['owner_user_id'=>$owner,'request_id'=>$current['id'],'request_revision'=>$revision,'watch_id'=>$current['watch_id'],
                'watch_revision'=>$current['watch_revision'],'policy_revision'=>$current['policy_revision'],'incident_revision'=>$current['incident_revision'],
                'authority_hash'=>$current['authority_hash'],'grant_stamp'=>$current['grant_stamp'],'head_sha'=>$current['head_sha'],
                'evidence_revision'=>$evidence,'watch_generation'=>(int)$observation['watch_generation'],
                'repository_id'=>(int)$observation['repository_id'],'installation_id'=>(int)$observation['installation_id'],
                'verified_epoch'=>(int)$observation['verified_epoch'],'expires_epoch'=>(int)$observation['verified_epoch']+30];
        });
        return ['reason'=>'eligible','retry_until'=>0,'proof'=>$proof];
    }catch(VP3OperatorOwnerGitHubExceptionV1 $e){$reason=$e->reason;}
    catch(Throwable){$reason='source_unavailable';}
    $done=$clock===null?time():$clock+(int)(microtime(true)-$started);
    vp3_operator_owner_github_hold_v1($pdo,$occurrence,$reason,$done,$retry);
    return ['reason'=>$reason,'retry_until'=>$retry,'proof'=>null];
}

/** Final local fence after the exact native reservation; no provider reads here. */
function vp3_operator_owner_github_transport_current_v1(PDO $pdo,array $plan,?int $clock=null):array
{
    $owner=(int)$plan['owner_user_id'];
    return section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$plan,$clock):array{
        $now=$clock??time();$r=vp3_operator_owner_github_row_v1($pdo,$owner,$plan['owner_github_request_id'],true);
        vp3_operator_owner_github_need_v1($r!==null&&$r['state']==='submitting','call_changed');
        $q=$pdo->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?'.vp3_phone_workspace_lock_v1($pdo));
        $q->execute([$owner,(int)$r['event_id'],(int)$r['start_epoch']]);$occurrence=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        vp3_operator_owner_github_need_v1($occurrence!==false,'call_changed');
        $current=vp3_operator_owner_github_plan_v1($pdo,$occurrence,$now,null,$plan['owner_github_proof']??null);
        vp3_operator_owner_github_need_v1(($current['reason']??'')==='eligible',$current['reason']??'source_changed');
        $carrier=vp3_phone_twilio_state_v100();
        vp3_operator_owner_github_need_v1(!empty($carrier['configured'])&&$carrier['account_sid']===$plan['account_sid']
            &&vp3_phone_browser_callback_v1('operator_answer',['event'=>'answer'])===$plan['fields']['Url']
            &&vp3_phone_browser_callback_v1('operator_answer',['event'=>'status'])===$plan['fields']['StatusCallback'],'carrier_changed');
        vp3_operator_owner_github_need_v1($current['fields']['From']===$plan['fields']['From']&&$current['fields']['To']===$plan['fields']['To'],'line_changed');
        $expires=$now+(int)$current['fields']['TimeLimit'];
        vp3_operator_owner_github_need_v1($expires<=(int)$r['end_epoch']&&(int)$r['call_expires_epoch']===0,'call_changed');
        $pdo->prepare("UPDATE phone_agent_github_call_requests_v1 SET call_expires_epoch=?,updated_epoch=? WHERE owner_user_id=? AND id=? AND state='submitting' AND call_expires_epoch=0")
            ->execute([$expires,$now,$owner,$r['id']]);
        $plan['fields']=array_replace($plan['fields'],$current['fields']);$plan['call_expires_epoch']=$expires;
        return $plan;
    });
}

/** Project native receipts without consulting mutable source permission or Calendar metadata. */
function vp3_operator_owner_github_sync_v1(PDO $pdo,int $owner,int $event,int $start,int $now):void
{
    $q=$pdo->prepare('SELECT * FROM phone_agent_github_call_requests_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?'.($pdo->inTransaction()?vp3_phone_workspace_lock_v1($pdo):''));
    $q->execute([$owner,$event,$start]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if(!$r)return;
    $q=$pdo->prepare('SELECT state,reason FROM phone_operator_occurrences_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?');
    $q->execute([$owner,$event,$start]);$o=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if(!$o)return;
    if(!in_array($o['state'],['prepared','submitting','submitted','uncertain','blocked','missed','ended'],true))return;
    $known=['answer_prompted','answer_consented','answer_declined','answer_no_input','answer_permission_changed',
        'conversation_active','conversation_completed','conversation_opted_out','conversation_silent','conversation_turn_limit',
        'conversation_reply_withheld','conversation_model_failed','conversation_ended','carrier_busy','carrier_failed',
        'carrier_no_answer','carrier_canceled','ended_before_consent'];
    $reason=in_array($o['reason'],$known,true)?$o['reason']:vp3_operator_owner_github_reason_v1($o['reason']);
    $notice=in_array($o['state'],['submitted','uncertain','blocked','missed'],true)?$o['state']:$r['call_chat_notice_state'];
    $changed=$notice!==''&&$notice!==$r['call_chat_notice_state'];
    $pdo->prepare('UPDATE phone_agent_github_call_requests_v1 SET state=?,reason=?,updated_epoch=?,call_chat_notice_state=?,call_chat_state=?,call_chat_message_id=?,call_chat_notice_epoch=?,call_chat_next_epoch=?,call_chat_reason=? WHERE owner_user_id=? AND id=?')
        ->execute([$o['state'],$reason,$now,$notice,$changed?'pending':$r['call_chat_state'],$changed?null:$r['call_chat_message_id'],
            $changed?$now:$r['call_chat_notice_epoch'],$changed?$now:$r['call_chat_next_epoch'],$changed?'delivery_pending':$r['call_chat_reason'],$owner,$r['id']]);
}

/** Called only in control flow that proves the carrier callable has not been entered. */
function vp3_operator_owner_github_release_before_transport_v1(PDO $pdo,array $plan,string $reason,int $now):bool
{
    $owner=(int)$plan['owner_user_id'];$reason=vp3_operator_owner_github_reason_v1($reason);
    if(!vp3_operator_owner_github_retryable_v1($reason))return false;
    return vp3_operator_owner_github_receipt_transaction_v1($pdo,$owner,static function()use($pdo,$plan,$owner,$reason,$now):bool{
        $q=$pdo->prepare('SELECT is_active FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo));$q->execute([$owner]);
        $active=(int)$q->fetchColumn();$q->closeCursor();if($active!==1)return false;
        $r=vp3_operator_owner_github_row_v1($pdo,$owner,$plan['owner_github_request_id'],true);
        if(!$r||$r['state']!=='submitting'||$now>=(int)$r['dial_deadline_epoch'])return false;
        $proof=$plan['owner_github_proof']??[];
        if(!is_string($proof['request_revision']??null)||!hash_equals($r['revision'],$proof['request_revision']))return false;
        $key=[$owner,(int)$r['event_id'],(int)$r['start_epoch']];
        $q=$pdo->prepare("SELECT state FROM phone_operator_occurrences_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?".vp3_phone_workspace_lock_v1($pdo));
        $q->execute($key);$state=$q->fetchColumn();$q->closeCursor();if($state!=='submitting')return false;
        $q=$pdo->prepare("DELETE FROM phone_operator_carrier_attempts_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='submitting' AND provider_sid IS NULL AND call_public_id IS NULL");
        $q->execute($key);if($q->rowCount()!==1)return false;
        $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET state='prepared',reason=?,observed_epoch=? WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='submitting'")->execute([$reason,$now,...$key]);
        $pdo->prepare('UPDATE phone_agent_github_call_requests_v1 SET call_expires_epoch=0,retry_until=? WHERE owner_user_id=? AND id=?')->execute([$now+5,$owner,$r['id']]);
        vp3_operator_owner_github_sync_v1($pdo,$key[0],$key[1],$key[2],$now);
        return true;
    });
}

function vp3_operator_owner_github_deliver_v1(PDO $pdo,int $owner,string $id,int $now):bool
{
    try{
        return section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$id,$now):bool{
            $r=vp3_operator_owner_github_row_v1($pdo,$owner,$id,true);
            if(!$r||!in_array($r['call_chat_notice_state'],['submitted','uncertain','blocked','missed'],true)
                ||$r['call_chat_state']==='delivered'||(int)$r['call_chat_next_epoch']>$now)return false;
            $scope=vp3_operator_owner_github_private_scope_v1($pdo,['id'=>$owner],(int)$r['selected_agent_id'],(int)$r['conversation_id'],true);
            $texts=['submitted'=>'The carrier accepted a call about a GitHub update.',
                'uncertain'=>'The carrier response is uncertain. This request will not be redialed automatically.',
                'blocked'=>'The GitHub update call stopped before carrier submission.',
                'missed'=>'The GitHub update call window ended before dialing.'];
            $text=$texts[$r['call_chat_notice_state']];
            if(in_array($r['call_chat_notice_state'],['blocked','missed'],true))
                $text.=' Last dialing check: '.(vp3_operator_owner_github_reasons_v1()[$r['reason']]??'Current permission or availability changed.');
            $text.=' Open your private GitHub workspace to review current details. '.url('/github-workspace.php');
            $q=$pdo->prepare('SELECT call_public_id FROM phone_operator_carrier_attempts_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?');
            $q->execute([$owner,(int)$r['event_id'],(int)$r['start_epoch']]);$public=$q->fetchColumn();$q->closeCursor();
            $key='github-call:'.$r['id'].':'.$r['call_chat_notice_state'];
            $receipt=vp3_phone_workspace_delivery_v1($pdo,['owner_user_id'=>$owner,'conversation_id'=>$scope['conversation_id'],
                'chat_agent_id'=>$scope['agent_id'],'public_id'=>is_string($public)&&$public!==''?$public:'github:'.$r['id']],
                'scheduled_outcome',$key,$text,['status'=>$r['reason']]);
            vp3_operator_owner_github_need_v1((int)($receipt['message_id']??0)>0,'delivery_unavailable');
            $pdo->prepare("UPDATE phone_agent_github_call_requests_v1 SET call_chat_state='delivered',call_chat_message_id=?,call_chat_next_epoch=0,call_chat_reason='delivery_complete' WHERE owner_user_id=? AND id=? AND call_chat_notice_state=?")
                ->execute([(int)$receipt['message_id'],$owner,$id,$r['call_chat_notice_state']]);
            return true;
        });
    }catch(Throwable){
        $pdo->prepare("UPDATE phone_agent_github_call_requests_v1 SET call_chat_state='deferred',call_chat_next_epoch=?,call_chat_reason='delivery_unavailable' WHERE owner_user_id=? AND id=? AND call_chat_state<>'delivered' AND call_chat_notice_state<>''")
            ->execute([$now+300,$owner,$id]);
        return false;
    }
}

function vp3_operator_owner_github_notices_v1(PDO $pdo,int $now,int $limit=20):array
{
    $counts=['delivered'=>0,'deferred'=>0];if(!vp3_github_escalations_ready_v1($pdo))return $counts;
    $q=$pdo->prepare("SELECT owner_user_id,id FROM phone_agent_github_call_requests_v1 WHERE call_chat_notice_state<>'' AND call_chat_state IN ('pending','deferred') AND call_chat_next_epoch<=? ORDER BY call_chat_next_epoch,id LIMIT ".max(1,min(50,$limit)));
    $q->execute([$now]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)
        $counts[vp3_operator_owner_github_deliver_v1($pdo,(int)$r['owner_user_id'],$r['id'],$now)?'delivered':'deferred']++;
    return $counts;
}

function vp3_operator_owner_github_expire_v1(PDO $pdo,int $now,int $limit=40):int
{
    if(!vp3_github_escalations_ready_v1($pdo))return 0;
    $q=$pdo->prepare("SELECT r.owner_user_id,r.event_id,r.start_epoch FROM phone_agent_github_call_requests_v1 r
        JOIN phone_operator_occurrences_v1 o ON o.owner_user_id=r.owner_user_id AND o.event_id=r.event_id AND o.start_epoch=r.start_epoch
        WHERE r.state='prepared' AND o.state='prepared' AND r.dial_deadline_epoch<=?
        ORDER BY r.dial_deadline_epoch,r.id LIMIT ".max(1,min(100,$limit)));
    $q->execute([$now]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$count=0;
    foreach($rows as $r){
        vp3_operator_owner_github_hold_v1($pdo,$r+['contact_id'=>0],'dial_window_expired',$now);
        $check=$pdo->prepare("SELECT 1 FROM phone_operator_occurrences_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='missed'");
        $check->execute([(int)$r['owner_user_id'],(int)$r['event_id'],(int)$r['start_epoch']]);$count+=(int)(bool)$check->fetchColumn();
    }
    return $count;
}

/** Speech checks may refresh a short-lived source proof; terminal receipts never do. */
function vp3_operator_owner_github_refresh_call_v1(PDO $pdo,int $owner,string $sid,int $now,?callable $http=null):bool
{
    if($pdo->inTransaction())throw new LogicException('Refresh GitHub call evidence outside a transaction.');
    $q=$pdo->prepare("SELECT r.* FROM phone_agent_github_call_requests_v1 r JOIN phone_operator_carrier_attempts_v1 a
        ON a.owner_user_id=r.owner_user_id AND a.event_id=r.event_id AND a.start_epoch=r.start_epoch
        WHERE r.owner_user_id=? AND a.provider_sid=? AND a.state='submitted' AND r.state='submitted'");
    $q->execute([$owner,$sid]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if(!$r)return false;
    $started=microtime(true);
    try{
        vp3_operator_owner_github_need_v1($now<(int)$r['call_expires_epoch'],'call_expired');
        $q=$pdo->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?');
        $q->execute([$owner,(int)$r['event_id'],(int)$r['start_epoch']]);$occurrence=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        vp3_operator_owner_github_need_v1($occurrence!==false,'call_changed');
        $plan=vp3_operator_owner_github_plan_v1($pdo,$occurrence,$now,$sid);
        $reason=$plan['reason']??'source_changed';
        if(in_array($reason,['source_required','source_unavailable'],true)){
            $fresh=vp3_github_watch_refresh_v1($pdo,$owner,$r['watch_id'],$r['watch_revision'],$r['grant_stamp'],$http,$now,microtime(true)+16);
            vp3_operator_owner_github_need_v1(($fresh['status']??'')==='verified',vp3_operator_owner_github_reason_v1($fresh['reason']??null));
        }else vp3_operator_owner_github_need_v1($reason==='eligible',$reason);
        $done=$now+(int)(microtime(true)-$started);
        $eligible=section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$r,$sid,$done):bool{
            $q=$pdo->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?'.vp3_phone_workspace_lock_v1($pdo));
            $q->execute([$owner,(int)$r['event_id'],(int)$r['start_epoch']]);$occurrence=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            return $occurrence!==false&&(vp3_operator_owner_github_plan_v1($pdo,$occurrence,$done,$sid)['reason']??'')==='eligible';
        });
        if($eligible)return true;
    }catch(Throwable){}
    vp3_operator_owner_github_receipt_transaction_v1($pdo,$owner,static function()use($pdo,$owner,$r,$now):void{
        $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET reason=CASE WHEN reason IN ('answer_consented','conversation_active') THEN 'conversation_reply_withheld'
            WHEN reason IN ('conversation_completed','conversation_silent','conversation_opted_out','conversation_reply_withheld','conversation_model_failed','conversation_turn_limit','conversation_ended') THEN reason
            ELSE 'answer_permission_changed' END
            WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='submitted'")
            ->execute([$owner,(int)$r['event_id'],(int)$r['start_epoch']]);
        vp3_operator_owner_github_sync_v1($pdo,$owner,(int)$r['event_id'],(int)$r['start_epoch'],$now);
    });
    return false;
}

/** A called party can stop this destination; voice never grants repository or incident actions. */
function vp3_operator_owner_github_withdraw_v1(PDO $pdo,array $context,string $speech,int $now):bool
{
    if(!isset($context['current']['owner_github_request_id'])
        ||preg_match('/\A\s*(?:stop calling(?: me)?|do not call(?: me)?(?: again)?|don[’\x27]t call(?: me)?(?: again)?|no more calls)[.! ]*\z/iuD',$speech)!==1)return false;
    $owner=(int)$context['row']['owner_user_id'];$hash=hash('sha256',$context['current']['fields']['To']);
    if(!vp3_operator_recipient_opted_out_v1($pdo,$owner,$hash,$pdo->inTransaction()))
        $pdo->prepare('INSERT INTO phone_operator_recipient_optouts_v1(owner_user_id,destination_hash,withdrawn_epoch) VALUES(?,?,?)')->execute([$owner,$hash,$now]);
    $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET reason='conversation_opted_out' WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='submitted'")
        ->execute([$owner,(int)$context['row']['event_id'],(int)$context['row']['start_epoch']]);
    vp3_operator_owner_github_sync_v1($pdo,$owner,(int)$context['row']['event_id'],(int)$context['row']['start_epoch'],$now);
    return true;
}

function vp3_operator_owner_github_reply_v1(PDO $pdo,array $plan,string $sid,int $step,string $speech,int $now):array
{
    return section12_owner_transaction($pdo,(int)$plan['owner_user_id'],static function()use($pdo,$plan,$sid,$now):array{
        $context=vp3_operator_conversation_context_v1($pdo,(int)$plan['owner_user_id'],$sid,$now,true);
        if(!$context||($context['current']['owner_github_request_id']??null)!==$plan['owner_github_request_id'])return ['ok'=>false];
        return ['ok'=>true,'answer'=>VP3_OPERATOR_OWNER_GITHUB_OPENING_V1];
    });
}
