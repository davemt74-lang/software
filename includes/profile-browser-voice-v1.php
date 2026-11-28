<?php
declare(strict_types=1);

/** Profile knowledge and responder authority over the existing Phone transport. */
require_once __DIR__.'/profile-browser-voice-schema-v1.php';
require_once __DIR__.'/profile-agent-accepted-turn-pa3.php';
require_once __DIR__.'/profile-agent-answer-v1.php';
require_once __DIR__.'/profile-voice-inference-v1.php';

function vp3_profile_browser_voice_row_v1(PDO $pdo,string $callId,int $step,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM profile_browser_voice_turns_v1 WHERE call_id=? AND step_number=?'.($lock?vp3_profile_handoff_lock_pa3($pdo):''));
    $q->execute([$callId,$step]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vp3_profile_browser_voice_marker_v1(array $call,int $step): array
{return ['contract'=>VP3_PROFILE_BROWSER_VOICE_V1,'call_id'=>$call['public_id'],'step_number'=>$step];}

/** Stored admission replaces browser cookies, never the permission checks. */
function vp3_profile_browser_voice_context_v1(PDO $pdo,array $call,bool $active=true): array
{
    $fresh=vp3_profile_browser_phone_row_v1($pdo,(string)$call['public_id'],$pdo->inTransaction());
    if(!$fresh)vp3_profile_agent_public_unavailable_v1();
    foreach(['owner_user_id','profile_agent_id','phone_agent_id','phone_number_id','profile_session_id','visitor_user_id','conversation_id'] as $key)
        if((int)$fresh[$key]!==(int)$call[$key])vp3_profile_agent_public_unavailable_v1();
    foreach(['provider_call_sid','provider_account_sid','credential_hash','visitor_auth_revision','session_fingerprint'] as $key)
        if(!is_string($fresh[$key]??null)||!hash_equals($fresh[$key],(string)($call[$key]??'')))vp3_profile_agent_public_unavailable_v1();
    if($active&&(vp3_profile_browser_phone_terminal_v1($fresh['state'])||$fresh['end_requested_ms']!==null
        ||vp3_profile_browser_phone_now_v1()>(int)$fresh['created_ms']+600000||$fresh['route_kind']!=='agent'))vp3_profile_agent_public_unavailable_v1();
    $authority=vp3_profile_browser_phone_authority_v1($pdo,$fresh);$owner=(int)$fresh['owner_user_id'];
    $ownerUser=profile_user_row($pdo,$owner);
    if(!$ownerUser||!vp3_observation_personal_permission_v1($pdo,$ownerUser,'profile_agent.access')
        ||!vp3_observation_personal_permission_v1($pdo,$ownerUser,'profile_chat.access'))vp3_profile_agent_public_unavailable_v1();
    $q=$pdo->prepare('SELECT * FROM user_agents WHERE id=? AND owner_user_id=? AND is_active=1');$q->execute([(int)$fresh['profile_agent_id'],$owner]);$agent=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT * FROM profile_visit_sessions WHERE id=? AND owner_user_id=?');$q->execute([(int)$fresh['profile_session_id'],$owner]);$session=$q->fetch(PDO::FETCH_ASSOC);
    $visitor=null;if((int)$fresh['visitor_user_id']>0){$q=$pdo->prepare('SELECT id,display_name,role,is_active,avatar_path FROM users WHERE id=? AND is_active=1');$q->execute([(int)$fresh['visitor_user_id']]);$visitor=$q->fetch(PDO::FETCH_ASSOC)?:null;if(!$visitor)vp3_profile_agent_public_unavailable_v1();}
    if(!$agent||!$session)vp3_profile_agent_public_unavailable_v1();
    if($active){
        if(vp3_profile_handoff_media_active_pa3d($pdo,$owner,(int)$fresh['conversation_id'],$pdo->inTransaction()))vp3_profile_agent_public_unavailable_v1();
        $route=vp3_phone_voice_current_route_v131($pdo,(string)$fresh['provider_call_sid'],1800,['conversation_active']);
        if(empty($route['accepted'])||!vp3_phone_voice_live_config_v140($pdo,$route))vp3_profile_agent_public_unavailable_v1();
    }
    return ['owner_user_id'=>$owner,'owner_user'=>$ownerUser,'profile'=>$authority['profile'],'agent'=>$agent,'agent_id'=>(int)$agent['id'],
        'visitor'=>$visitor,'session'=>$session,'session_id'=>(int)$session['id'],'conversation'=>$authority['conversation'],
        'conversation_authority'=>['contract'=>'vp3.profile-conversation-authority.v1','transport'=>'native','owner_user_id'=>$owner,
            'visitor_user_id'=>(int)$fresh['visitor_user_id'],'credential_hash'=>$fresh['credential_hash']],
        'accepted_visitor_auth_revision'=>$fresh['visitor_auth_revision']];
}

/** Narrow exception to the browser-media hold, called only inside PA3 admission. */
function vp3_profile_browser_voice_admission_v1(PDO $pdo,array $ctx,array $conversation,int $messageId,array $call): bool
{
    if(!$pdo->inTransaction()||!vp3_profile_browser_voice_ready_v1($pdo))return false;
    $step=$call['voice_step_number']??0;if(!is_int($step)||$step<1||$step>8)return false;
    $live=vp3_profile_browser_voice_context_v1($pdo,$call);
    if(vp3_profile_handoff_media_active_pa3d($pdo,(int)$call['owner_user_id'],(int)$call['conversation_id'],true))return false;
    foreach(['owner_user_id','agent_id','session_id'] as $key)if((int)$ctx[$key]!==(int)$live[$key])return false;
    if((int)$conversation['id']!==(int)$call['conversation_id']||$ctx['conversation_authority']!==$live['conversation_authority'])return false;
    $map=vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],$step,true);
    if(!$map||$map['state']!=='processing'||$map['handoff_turn_id']!==null||(int)$map['visitor_message_id']!==$messageId
        ||(int)$map['owner_user_id']!==(int)$call['owner_user_id']||(int)$map['profile_agent_id']!==(int)$call['profile_agent_id']
        ||(int)$map['conversation_id']!==(int)$conversation['id'])return false;
    $q=$pdo->prepare("SELECT message,context_json FROM profile_agent_messages WHERE id=? AND conversation_id=? AND sender_type='visitor'");$q->execute([$messageId,(int)$conversation['id']]);$message=$q->fetch(PDO::FETCH_ASSOC);
    $metadata=$message?json_decode((string)$message['context_json'],true):null;
    return $message&&hash_equals($map['speech_hash'],hash('sha256',$message['message']))
        &&($metadata['profile_voice']??null)===vp3_profile_browser_voice_marker_v1($call,$step);
}

/** Claim only the new, still-unexposed PA3 job, inside carrier-step admission. */
function vp3_profile_browser_voice_claim_v1(PDO $pdo,array $turn,array $call): array
{
    if(!$pdo->inTransaction()||$turn['state']!=='agent_ready')vp3_profile_handoff_error_pa3();
    $job=vp3_profile_handoff_job_pa3($pdo,$turn,true);$run=$job['run'];$action=$job['action'];$owner=(int)$turn['owner_user_id'];
    if($run['status']!=='paused'||$action['status']!=='queued'||(int)$run['attempt_count']!==0||(int)$action['attempt_count']!==0
        ||!empty($run['current_action_id'])||!empty($run['lease_token'])||!empty($run['paused_at'])||!empty($run['paused_from_status'])||!empty($run['pause_requested_at'])
        ||!agent_work_dependencies_satisfied_v174($pdo,$owner,(int)$turn['run_id'])||!agent_job_dependencies_satisfied_v1900($pdo,$owner,(int)$turn['action_id']))vp3_profile_handoff_error_pa3();
    $lease=bin2hex(random_bytes(32));$worker='profile-voice:'.$call['public_id'];$expires=gmdate('Y-m-d H:i:s',time()+30);
    $pdo->prepare("UPDATE agent_workflow_actions SET status='executing',attempt_count=1,started_at=UTC_TIMESTAMP(),heartbeat_at=UTC_TIMESTAMP(),progress_percent=0,progress_message='Profile voice reply' WHERE id=? AND run_id=? AND owner_user_id=? AND status='queued'")->execute([(int)$turn['action_id'],(int)$turn['run_id'],$owner]);
    $pdo->prepare("UPDATE agent_workflow_runs SET status='executing',current_action_id=?,attempt_count=1,started_at=UTC_TIMESTAMP(),lease_owner=?,lease_token=?,lease_expires_at=?,heartbeat_at=UTC_TIMESTAMP(),progress_percent=0,progress_message='Profile voice reply' WHERE id=? AND owner_user_id=? AND status='paused'")->execute([(int)$turn['action_id'],$worker,$lease,$expires,(int)$turn['run_id'],$owner]);
    agent_workflow_event_v1400($pdo,$owner,(int)$turn['run_id'],'job_claimed','paused','executing','executor','Signed Profile voice turn claimed.', ['action_id'=>(int)$turn['action_id'],'executor'=>'cloud','worker_id'=>$worker,'lease_seconds'=>30]);
    $pdo->prepare("UPDATE profile_agent_handoff_turns_pa3 SET state='agent_running',version=version+1,execution_lease_token=?,updated_at=? WHERE id=? AND owner_user_id=?")->execute([$lease,vp3_profile_handoff_date_pa3(),(int)$turn['id'],$owner]);
    return ['run_id'=>(int)$turn['run_id'],'action'=>['id'=>(int)$turn['action_id'],'attempt_count'=>1],'lease_token'=>$lease,'worker_id'=>$worker,'executor'=>'cloud'];
}

/** The exact call replaces only its own media hold; every other fence remains. */
function vp3_profile_browser_voice_fence_v1(PDO $pdo,array $call,array $map,array $turn,array $claim,array $context=[],array $historySources=[]): array
{
    $ctx=vp3_profile_browser_voice_context_v1($pdo,$call);$lock=$pdo->inTransaction();
    $current=vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],(int)$map['step_number'],$lock);
    $thread=vp3_profile_handoff_thread_pa3($pdo,(int)$call['owner_user_id'],(int)$call['conversation_id'],$lock);
    $fresh=vp3_profile_handoff_row_pa3($pdo,(int)$turn['id'],$lock);
    if(!$current||$current['state']!=='processing'||(int)$current['handoff_turn_id']!==(int)$turn['id']
        ||(int)$current['visitor_message_id']!==(int)$turn['visitor_message_id']||(int)$current['owner_user_id']!==(int)$call['owner_user_id']
        ||(int)$current['profile_agent_id']!==(int)$call['profile_agent_id']||(int)$current['conversation_id']!==(int)$call['conversation_id']
        ||!hash_equals((string)$current['speech_hash'],(string)$map['speech_hash'])||!hash_equals((string)$current['response_token'],(string)$map['response_token'])
        ||!$fresh||$fresh['state']!=='agent_running'||(int)$fresh['version']!==(int)$turn['version']||!empty($fresh['answer_message_id'])
        ||!hash_equals((string)$fresh['execution_lease_token'],(string)$claim['lease_token'])||!$thread||$thread['mode']!=='agent'
        ||(int)$fresh['conversation_epoch']!==(int)$thread['epoch']||$ctx['conversation']['status']!=='open'
        ||!hash_equals($map['response_token'],vp3_profile_agent_response_token_v1($pdo,(int)$call['conversation_id']))
        ||vp3_profile_owner_request_pending_v1($pdo,(int)$call['owner_user_id'],(int)$call['conversation_id']))vp3_profile_handoff_error_pa3();
    $policy=vp3_profile_response_settings_v1($pdo,(int)$call['owner_user_id'],$lock);
    if($policy['mode']!=='automated'||(int)$policy['revision']!==(int)$map['response_policy_revision'])vp3_profile_handoff_error_pa3();
    $run=vp3_profile_handoff_lease_pa3($pdo,$fresh,$claim,$lock);
    if(!empty($run['pause_requested_at'])||!agent_work_dependencies_satisfied_v174($pdo,(int)$call['owner_user_id'],(int)$turn['run_id'])
        ||!agent_job_dependencies_satisfied_v1900($pdo,(int)$call['owner_user_id'],(int)$turn['action_id']))vp3_profile_handoff_error_pa3();
    $accepted=vp3_profile_agent_accepted_context_pa3($pdo,$fresh,$lock);
    if(!vp3_profile_agent_public_sources_current_v1($pdo,$accepted,$context,$historySources))vp3_profile_agent_public_unavailable_v1();
    return vp3_profile_agent_accepted_context_pa3($pdo,$fresh,$lock);
}

function vp3_profile_browser_voice_phone_result_v1(PDO $pdo,array $call,array $map,string $reply,bool $ready=true): void
{
    $pdo->prepare('UPDATE phone_voice_turns_v140 SET response_text=?,state=? WHERE call_sid=? AND step_number=? AND owner_user_id=? AND agent_id=? AND speech_hash=?')
        ->execute([$reply,$ready?'ready':'failed',$call['provider_call_sid'],(int)$map['step_number'],(int)$call['owner_user_id'],(int)$call['phone_agent_id'],$map['speech_hash']]);
}

/** No answer is invented when a responder or permission changes mid-turn. */
function vp3_profile_browser_voice_suppress_v1(PDO $pdo,array $call,array $map): void
{
    $pdo->prepare("UPDATE profile_browser_voice_turns_v1 SET state='suppressed',completed_at_ms=? WHERE call_id=? AND step_number=? AND state='processing'")->execute([vp3_profile_browser_phone_now_v1(),$call['public_id'],(int)$map['step_number']]);
    vp3_profile_browser_voice_phone_result_v1($pdo,$call,$map,'',false);
    $turn=vp3_profile_handoff_row_pa3($pdo,(int)($map['handoff_turn_id']??0),true);
    if($turn&&in_array($turn['state'],['agent_ready','agent_running'],true)){
        $pdo->prepare("UPDATE profile_agent_handoff_turns_pa3 SET state='blocked',version=version+1,execution_lease_token='',last_error_class='voice_authority_changed',updated_at=? WHERE id=?")->execute([vp3_profile_handoff_date_pa3(),(int)$turn['id']]);
        $pdo->prepare("UPDATE agent_workflow_runs SET status='paused',lease_owner='',lease_token='',lease_expires_at=NULL,heartbeat_at=NULL,current_action_id=NULL,next_attempt_at=NULL,progress_message='Profile voice authority changed' WHERE id=? AND owner_user_id=? AND status NOT IN ('completed','failed','cancelled')")->execute([(int)$turn['run_id'],(int)$turn['owner_user_id']]);
        $pdo->prepare("UPDATE agent_workflow_actions SET status='queued',heartbeat_at=NULL WHERE id=? AND run_id=? AND owner_user_id=? AND status='executing'")->execute([(int)$turn['action_id'],(int)$turn['run_id'],(int)$turn['owner_user_id']]);
    }
}

/** Persist the same owner request and receipt used by Profile text. */
function vp3_profile_browser_voice_submit_v1(PDO $pdo,array $call,array $map,array $ctx,string $reason): string
{
    $turn=vp3_profile_handoff_row_pa3($pdo,(int)$map['handoff_turn_id'],true);
    if(!$turn||in_array($turn['state'],['replied','cancelled'],true)||!empty($turn['answer_message_id'])){vp3_profile_browser_voice_suppress_v1($pdo,$call,$map);return '';}
    $request=vp3_profile_owner_request_create_v1($pdo,$ctx,$ctx['conversation'],(int)$map['visitor_message_id'],$reason);
    $q=$pdo->prepare("SELECT message,context_json FROM profile_agent_messages WHERE id=? AND conversation_id=? AND sender_type='receipt'");$q->execute([(int)$request['receipt_message_id'],(int)$call['conversation_id']]);$receipt=$q->fetch(PDO::FETCH_ASSOC);
    if(!$receipt)throw new RuntimeException('Profile voice submission receipt is unavailable.');
    $metadata=json_decode((string)$receipt['context_json'],true);if(!is_array($metadata))throw new RuntimeException('Profile voice submission provenance is unavailable.');
    $metadata['profile_voice']=vp3_profile_browser_voice_marker_v1($call,(int)$map['step_number']);
    $pdo->prepare('UPDATE profile_agent_messages SET context_json=? WHERE id=? AND conversation_id=?')->execute([json_encode($metadata,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$request['receipt_message_id'],(int)$call['conversation_id']]);
    $token=vp3_profile_agent_response_token_v1($pdo,(int)$call['conversation_id'],true);
    $pdo->prepare("UPDATE profile_browser_voice_turns_v1 SET state='submitted',owner_request_id=?,response_token=?,completed_at_ms=? WHERE call_id=? AND step_number=? AND state='processing'")->execute([(int)$request['id'],$token,vp3_profile_browser_phone_now_v1(),$call['public_id'],(int)$map['step_number']]);
    $pdo->prepare("UPDATE profile_agent_handoff_turns_pa3 SET state=?,version=version+1,execution_lease_token='',last_error_class='',updated_at=? WHERE id=? AND owner_user_id=?")->execute([$turn['state']==='owner_claimed'?'owner_claimed':'owner_requested',vp3_profile_handoff_date_pa3(),(int)$turn['id'],(int)$call['owner_user_id']]);
    $pdo->prepare("UPDATE agent_workflow_runs SET status='paused',lease_owner='',lease_token='',lease_expires_at=NULL,heartbeat_at=NULL,current_action_id=NULL,next_attempt_at=NULL,progress_message='Waiting for owner response' WHERE id=? AND owner_user_id=? AND status NOT IN ('completed','failed','cancelled')")->execute([(int)$turn['run_id'],(int)$call['owner_user_id']]);
    $pdo->prepare("UPDATE agent_workflow_actions SET status='queued',available_at=NULL,heartbeat_at=NULL WHERE id=? AND run_id=? AND owner_user_id=? AND status IN ('queued','executing')")->execute([(int)$turn['action_id'],(int)$turn['run_id'],(int)$call['owner_user_id']]);
    vp3_profile_browser_voice_phone_result_v1($pdo,$call,$map,$receipt['message']);
    if(function_exists('vp3_profile_projection_oblige_turn_pa4b'))vp3_profile_projection_oblige_turn_pa4b($pdo,(int)$call['owner_user_id'],(int)$turn['id'],(int)$request['receipt_message_id']);
    return (string)$receipt['message'];
}

/** A lost worker cannot turn a paid carrier retry into a second model attempt. */
function vp3_profile_browser_voice_recover_v1(PDO $pdo,array $call,array $map,bool $terminal=false): void
{
    if(!$pdo->inTransaction()||$map['state']!=='processing')return;
    if(!$terminal&&vp3_profile_browser_phone_now_v1()<(int)$map['created_at_ms']+15000)return;
    try{$ctx=vp3_profile_browser_voice_context_v1($pdo,$call,!$terminal);$policy=vp3_profile_response_settings_v1($pdo,(int)$call['owner_user_id'],true);
        vp3_profile_browser_voice_submit_v1($pdo,$call,$map,$ctx,$policy['mode']==='user_responses'?'user_responses':'service_unavailable');
    }catch(VP3ProfileAgentPublicException|VP3ProfileBrowserPhoneException|VP3ProfileCallException|VP3ProfileResponseException|VP3ProfileHandoffException){vp3_profile_browser_voice_suppress_v1($pdo,$call,$map);}
}

/** Called only after the exact parent has terminal evidence, before text resumes. */
function vp3_profile_browser_voice_settled_v1(PDO $pdo,array $call): void
{
    if(!vp3_profile_browser_voice_ready_v1($pdo))return;
    $q=$pdo->prepare("SELECT * FROM profile_browser_voice_turns_v1 WHERE call_id=? AND state='processing' ORDER BY step_number".vp3_profile_handoff_lock_pa3($pdo));$q->execute([$call['public_id']]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $map)vp3_profile_browser_voice_recover_v1($pdo,$call,$map,true);
    $owner=(int)$call['owner_user_id'];$cid=(int)$call['conversation_id'];$thread=vp3_profile_handoff_thread_pa3($pdo,$owner,$cid,true);
    if($thread&&$thread['mode']==='agent'&&vp3_profile_owner_request_pending_v1($pdo,$owner,$cid)){
        try{$ctx=vp3_profile_browser_voice_context_v1($pdo,$call,false);$policy=vp3_profile_response_settings_v1($pdo,$owner,true);
            vp3_profile_handoff_mode_pa3($pdo,$owner,$cid,'owner_waiting','none','auto',$ctx,$policy['mode']==='user_responses'?'user_responses':'knowledge_gap');
        }catch(VP3ProfileAgentPublicException|VP3ProfileBrowserPhoneException|VP3ProfileCallException|VP3ProfileResponseException|VP3ProfileHandoffException){/* Revocation never grants a new responder. */}
    }
}

function vp3_profile_browser_voice_twiml_v1(PDO $pdo,array $call,int $step,string $callback,string $reply,bool $end=false): array
{
    if($end||$step===8){
        // Emitting Hangup is not proof the carrier received this response.
        // Keep the exact saved answer/receipt replayable until terminal evidence.
        // A submitted turn rejects later questions; step eight has no successor.
        return ['accepted'=>true,'twiml'=>vp3_phone_voice_end_v140($reply)];
    }
    return ['accepted'=>true,'twiml'=>vp3_phone_voice_gather_v140('',$callback,$reply,$step+1)];
}

/** Publication and replay share the final responder/source disclosure fence. */
function vp3_profile_browser_voice_answer_authority_v1(PDO $pdo,array $call,array $map): array
{
    vp3_profile_browser_voice_context_v1($pdo,$call);$lock=$pdo->inTransaction();
    $turn=vp3_profile_handoff_row_pa3($pdo,(int)$map['handoff_turn_id'],$lock);
    $thread=vp3_profile_handoff_thread_pa3($pdo,(int)$call['owner_user_id'],(int)$call['conversation_id'],$lock);
    $policy=vp3_profile_response_settings_v1($pdo,(int)$call['owner_user_id'],$lock);
    if($map['state']!=='answered'||(int)$map['owner_user_id']!==(int)$call['owner_user_id']||(int)$map['profile_agent_id']!==(int)$call['profile_agent_id']
        ||(int)$map['conversation_id']!==(int)$call['conversation_id']||!$turn||$turn['state']!=='replied'||(int)$turn['answer_message_id']!==(int)$map['answer_message_id']
        ||(int)$turn['owner_user_id']!==(int)$call['owner_user_id']||(int)$turn['profile_agent_id']!==(int)$call['profile_agent_id']
        ||(int)$turn['conversation_id']!==(int)$call['conversation_id']||(int)$turn['visitor_message_id']!==(int)$map['visitor_message_id']
        ||!$thread||$thread['mode']!=='agent'||(int)$turn['conversation_epoch']!==(int)$thread['epoch']
        ||$policy['mode']!=='automated'||(int)$policy['revision']!==(int)$map['response_policy_revision']
        ||!hash_equals($map['response_token'],vp3_profile_agent_response_token_v1($pdo,(int)$call['conversation_id']))
        ||vp3_profile_owner_request_pending_v1($pdo,(int)$call['owner_user_id'],(int)$call['conversation_id']))vp3_profile_agent_public_unavailable_v1();
    $ctx=vp3_profile_agent_accepted_context_pa3($pdo,$turn,$lock);$deps=json_decode((string)$map['source_dependencies_json'],true);
    if(!is_array($deps)||!array_is_list($deps)||!vp3_profile_agent_public_sources_current_v1($pdo,$ctx,[],[$deps]))vp3_profile_agent_public_unavailable_v1();
    return $ctx;
}

/** Replay is a fresh disclosure decision, even for a previously paid answer. */
function vp3_profile_browser_voice_replay_v1(PDO $pdo,array $call,array $map,string $callback): array
{
    try{
        $ctx=vp3_profile_browser_voice_context_v1($pdo,$call);$step=(int)$map['step_number'];
        if($map['state']==='submitted'){
            $q=$pdo->prepare('SELECT r.status,m.message FROM profile_agent_owner_requests_v1 r INNER JOIN profile_agent_messages m ON m.id=r.receipt_message_id AND m.conversation_id=r.conversation_id WHERE r.id=? AND r.owner_user_id=? AND r.conversation_id=? AND r.visitor_message_id=?');$q->execute([(int)$map['owner_request_id'],(int)$call['owner_user_id'],(int)$call['conversation_id'],(int)$map['visitor_message_id']]);$request=$q->fetch(PDO::FETCH_ASSOC);
            $reply=$request&&$request['status']==='waiting'?(string)$request['message']:'Your question is saved. Check the Profile conversation for its response.';
            return vp3_profile_browser_voice_twiml_v1($pdo,$call,$step,$callback,$reply,true);
        }
        if($map['state']!=='answered')return ['accepted'=>true,'twiml'=>vp3_phone_voice_end_v140('Your question is saved in the Profile conversation. Please check there for its response.')];
        $turn=vp3_profile_handoff_row_pa3($pdo,(int)$map['handoff_turn_id']);$thread=vp3_profile_handoff_thread_pa3($pdo,(int)$call['owner_user_id'],(int)$call['conversation_id']);$policy=vp3_profile_response_settings_v1($pdo,(int)$call['owner_user_id']);
        if(!$turn||$turn['state']!=='replied'||(int)$turn['answer_message_id']!==(int)$map['answer_message_id']||!$thread||$thread['mode']!=='agent'
            ||(int)$turn['conversation_epoch']!==(int)$thread['epoch']||$policy['mode']!=='automated'||(int)$policy['revision']!==(int)$map['response_policy_revision']
            ||!hash_equals($map['response_token'],vp3_profile_agent_response_token_v1($pdo,(int)$call['conversation_id']))||vp3_profile_owner_request_pending_v1($pdo,(int)$call['owner_user_id'],(int)$call['conversation_id']))vp3_profile_agent_public_unavailable_v1();
        $ctx=vp3_profile_agent_accepted_context_pa3($pdo,$turn);
        $deps=json_decode((string)$map['source_dependencies_json'],true);
        if(!is_array($deps)||!array_is_list($deps)||!vp3_profile_agent_public_sources_current_v1($pdo,$ctx,[],[$deps]))vp3_profile_agent_public_unavailable_v1();
        $q=$pdo->prepare("SELECT p.response_text,m.context_json FROM phone_voice_turns_v140 p INNER JOIN profile_agent_messages m ON m.id=? AND m.conversation_id=? AND m.sender_type='agent' WHERE p.call_sid=? AND p.step_number=? AND p.owner_user_id=? AND p.agent_id=? AND p.speech_hash=? AND p.state='ready'");$q->execute([(int)$map['answer_message_id'],(int)$call['conversation_id'],$call['provider_call_sid'],$step,(int)$call['owner_user_id'],(int)$call['phone_agent_id'],$map['speech_hash']]);$saved=$q->fetch(PDO::FETCH_ASSOC);
        $metadata=$saved?json_decode((string)$saved['context_json'],true):null;
        if(!$saved||($metadata['profile_voice']??null)!==vp3_profile_browser_voice_marker_v1($call,$step)||($metadata['source_dependencies']??null)!==$deps)vp3_profile_agent_public_unavailable_v1();
        vp3_profile_browser_voice_answer_authority_v1($pdo,$call,$map);
        return vp3_profile_browser_voice_twiml_v1($pdo,$call,$step,$callback,(string)$saved['response_text']);
    }catch(VP3ProfileAgentPublicException|VP3ProfileBrowserPhoneException|VP3ProfileCallException|VP3ProfileHandoffException){return ['accepted'=>false,'reason'=>'profile_voice_changed'];}
}

/** A late timeout or goodbye cannot cancel a newer accepted question. */
function vp3_profile_browser_voice_control_v1(PDO $pdo,array $call,string $speech,int $step,string $callback): array
{
    return vp3_profile_handoff_atomic_pa3($pdo,function()use($pdo,$call,$speech,$step,$callback){
        vp3_profile_browser_phone_owner_lock_v1($pdo,(int)$call['owner_user_id']);vp3_profile_browser_voice_context_v1($pdo,$call);
        $q=$pdo->prepare('SELECT step_number,state FROM profile_browser_voice_turns_v1 WHERE call_id=? ORDER BY step_number DESC LIMIT 1'.vp3_profile_handoff_lock_pa3($pdo));$q->execute([$call['public_id']]);$latest=$q->fetch(PDO::FETCH_ASSOC);$last=$latest?(int)$latest['step_number']:0;
        $q=$pdo->prepare('SELECT step_number FROM phone_voice_turns_v140 WHERE call_sid=? ORDER BY step_number DESC LIMIT 1');$q->execute([$call['provider_call_sid']]);$phone=(int)$q->fetchColumn();
        if($step!==$last+1||$phone!==$last||($latest&&$latest['state']!=='answered'))return ['accepted'=>false,'reason'=>'step_out_of_sequence'];
        if($speech!==''){
            $pdo->prepare("UPDATE phone_voice_calls_v130 SET state='completed' WHERE provider='twilio' AND provider_call_sid=? AND state='conversation_active'")->execute([$call['provider_call_sid']]);
            return vp3_profile_browser_voice_twiml_v1($pdo,$call,$step,$callback,'Thanks for calling. Goodbye.',true);
        }
        $route=vp3_phone_voice_current_route_v131($pdo,$call['provider_call_sid'],1800,['conversation_active']);if(empty($route['accepted']))return ['accepted'=>false,'reason'=>'call_not_authorized'];
        $pdo->prepare("UPDATE phone_voice_calls_v130 SET state='voicemail_fallback' WHERE provider='twilio' AND provider_call_sid=? AND state='conversation_active'")->execute([$call['provider_call_sid']]);
        vp3_profile_browser_phone_route_v1($pdo,$call['provider_call_sid'],'voicemail');
        return ['accepted'=>true,'twiml'=>vp3_phone_voicemail_twiml_v1($pdo,$route,$call['provider_call_sid'],'',$callback),'fallback'=>'voicemail'];
    });
}

/** Entry point is reachable only after the exact carrier URL/signature was checked. */
function vp3_profile_browser_voice_turn_v1(PDO $pdo,array $call,string $speech,int $step,string $callback,?callable $generator=null): array
{
    if(!vp3_profile_browser_voice_ready_v1($pdo))return ['accepted'=>true,'twiml'=>vp3_phone_voice_end_v140('Profile voice is unavailable. Please use the Profile chat.')];
    if($pdo->inTransaction())throw new RuntimeException('Profile voice cannot infer inside a transaction.');
    if($speech===''||preg_match('/^\s*(?:goodbye|bye|hang up|end call|stop call)[.! ]*$/iu',$speech))return vp3_profile_browser_voice_control_v1($pdo,$call,$speech,$step,$callback);
    $hash=hash('sha256',$speech);$new=false;$claim=null;$turn=null;
    try{
        $admitted=vp3_profile_handoff_atomic_pa3($pdo,function()use($pdo,$call,$speech,$step,$hash,&$new,&$claim,&$turn){
            vp3_profile_browser_phone_owner_lock_v1($pdo,(int)$call['owner_user_id']);$ctx=vp3_profile_browser_voice_context_v1($pdo,$call);
            $q=$pdo->prepare('SELECT * FROM profile_browser_voice_turns_v1 WHERE call_id=? ORDER BY step_number DESC LIMIT 1'.vp3_profile_handoff_lock_pa3($pdo));$q->execute([$call['public_id']]);$latest=$q->fetch(PDO::FETCH_ASSOC);$last=$latest?(int)$latest['step_number']:0;
            $q=$pdo->prepare('SELECT step_number,speech_hash FROM phone_voice_turns_v140 WHERE call_sid=? ORDER BY step_number DESC LIMIT 1');$q->execute([$call['provider_call_sid']]);$phone=$q->fetch(PDO::FETCH_ASSOC);
            if(($phone?(int)$phone['step_number']:0)!==$last||$step<$last||$step>$last+1)return ['error'=>'step_out_of_sequence'];
            if($step===$last){
                if(!$latest||!hash_equals($latest['speech_hash'],$hash)||!hash_equals((string)$phone['speech_hash'],$hash))return ['error'=>'turn_replay_conflict'];
                vp3_profile_browser_voice_recover_v1($pdo,$call,$latest);return vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],$step,true);
            }
            if($latest&&$latest['state']!=='answered')return ['error'=>'previous_turn_incomplete'];
            $cid=(int)$call['conversation_id'];$owner=(int)$call['owner_user_id'];$policy=vp3_profile_response_settings_v1($pdo,$owner,true);
            $pdo->prepare("INSERT INTO profile_agent_messages(conversation_id,sender_type,sender_user_id,message,context_json) VALUES(?,'visitor',?,?,?)")->execute([$cid,(int)$call['visitor_user_id']?:null,$speech,json_encode(['profile_voice'=>vp3_profile_browser_voice_marker_v1($call,$step)],JSON_THROW_ON_ERROR)]);$mid=(int)$pdo->lastInsertId();
            $responseToken=vp3_profile_agent_response_token_v1($pdo,$cid,true);if($responseToken==='')vp3_profile_agent_public_unavailable_v1();
            $pdo->prepare("INSERT INTO phone_voice_turns_v140(call_sid,step_number,owner_user_id,agent_id,speech_hash,speech_text,state) VALUES(?,?,?,?,?,?,'processing')")->execute([$call['provider_call_sid'],$step,$owner,(int)$call['phone_agent_id'],$hash,$speech]);
            $pdo->prepare("INSERT INTO profile_browser_voice_turns_v1(call_id,step_number,owner_user_id,profile_agent_id,conversation_id,visitor_message_id,speech_hash,state,source_dependencies_json,response_policy_revision,response_token,created_at_ms) VALUES(?,?,?,?,?,?,?,'processing','[]',?,?,?)")->execute([$call['public_id'],$step,$owner,(int)$call['profile_agent_id'],$cid,$mid,$hash,(int)$policy['revision'],$responseToken,vp3_profile_browser_phone_now_v1()]);
            $pdo->prepare('UPDATE profile_visit_sessions SET last_message_at=NOW(),last_seen_at=NOW() WHERE id=? AND owner_user_id=?')->execute([(int)$ctx['session_id'],$owner]);
            $pdo->prepare('UPDATE profile_agent_conversations SET last_summary=?,last_message_at=NOW(),updated_at=NOW() WHERE id=? AND owner_user_id=?')->execute([mb_strimwidth($speech,0,900,'…'),$cid,$owner]);
            profile_agent_message_received_v1341($pdo,$ctx['profile'],$ctx['agent'],vp3_profile_agent_public_event_session_v1($ctx),$ctx['conversation'],$mid,$speech);
            $ctx['accepted_message_sha256']=$hash;
            $turn=vp3_profile_handoff_admit_pa3($pdo,$ctx,$ctx['conversation'],$mid,substr(hash('sha256','profile-voice|'.$call['public_id'].'|'.$step),0,32),vp3_profile_agent_accepted_snapshot_pa3($ctx),'auto',false,$call+['voice_step_number'=>$step]);
            $pdo->prepare('UPDATE profile_browser_voice_turns_v1 SET handoff_turn_id=? WHERE call_id=? AND step_number=?')->execute([(int)$turn['id'],$call['public_id'],$step]);
            $map=vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],$step,true);$new=true;
            if($policy['mode']==='user_responses'||$turn['state']!=='agent_ready'||vp3_profile_owner_request_pending_v1($pdo,$owner,$cid)){
                vp3_profile_browser_voice_submit_v1($pdo,$call,$map,$ctx,$policy['mode']==='user_responses'?'user_responses':'knowledge_gap');
            }else{$claim=vp3_profile_browser_voice_claim_v1($pdo,$turn,$call);$turn=vp3_profile_handoff_row_pa3($pdo,(int)$turn['id'],true);vp3_profile_browser_voice_fence_v1($pdo,$call,$map,$turn,$claim);}
            return vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],$step,true);
        });
        if(isset($admitted['error']))return ['accepted'=>false,'reason'=>$admitted['error']];
        if(!$new||$admitted['state']!=='processing')return vp3_profile_browser_voice_replay_v1($pdo,$call,$admitted,$callback);
        $map=$admitted;$ctx=vp3_profile_browser_voice_fence_v1($pdo,$call,$map,$turn,$claim);
        $historical=vp3_profile_agent_public_history_v1($pdo,$ctx,(int)$call['conversation_id'],(int)$map['visitor_message_id']);
        $context=profile_agent_context($pdo,$ctx['profile'],$ctx['agent'],$ctx['visitor'],$speech,false);
        require_once __DIR__.'/profile-agent-transcription-context.php';
        foreach(profile_agent_transcript_brain_context_v255($pdo,$ctx['owner_user'],$ctx['agent'],$ctx['visitor'],$speech,(int)$call['conversation_id']) as $item)$context[]=$item;
        $context=array_slice($context,0,24);$historySources=$historical['source_sets'];
        $guard=static function()use($pdo,$call,$map,$turn,$claim,$context,$historySources):void{vp3_profile_browser_voice_fence_v1($pdo,$call,$map,$turn,$claim,$context,$historySources);};
        $infer=static function($query,$history,$supplied,$ownerUser,$scope,$control)use($call,$step,$generator,$guard):array{
            $control['profile_voice_call_id']=$call['public_id'];$control['profile_voice_step']=$step;$control['profile_voice_conversation_id']=(int)$call['conversation_id'];
            $guard();if(($remaining=vp3_ai_budget_remaining_v1())!==null&&$remaining<=0.05)return ['ok'=>false];
            return $generator?$generator($query,$history,$supplied,$ownerUser,$scope,$control,$guard):vp3_profile_voice_infer_v1($query,$history,$supplied,$ownerUser,$scope,$control,$guard);
        };
        $generated=vp3_profile_answer_generate_v1($pdo,$ctx,$speech,$historical['messages'],$context,$guard,$infer);
        vp3_profile_handoff_atomic_pa3($pdo,function()use($pdo,$call,$map,$turn,$claim,$generated,$context,$historySources){
            vp3_profile_browser_phone_owner_lock_v1($pdo,(int)$call['owner_user_id']);$ctx=vp3_profile_browser_voice_fence_v1($pdo,$call,$map,$turn,$claim,empty($generated['needs_owner'])?$context:[],empty($generated['needs_owner'])?$historySources:[]);
            if(!empty($generated['needs_owner'])){vp3_profile_browser_voice_submit_v1($pdo,$call,$map,$ctx,(string)$generated['owner_request_reason']);return;}
            $answer=trim((string)$generated['answer']);if($answer===''||mb_strlen($answer)>20000)throw new RuntimeException('Profile voice answer is unavailable.');
            $deps=vp3_profile_agent_public_source_dependencies_v1($context,$historySources);$sources=[];foreach($context as $item)if(!in_array($item['source'],['profile:identity','profile:rules'],true))$sources[]=['source'=>$item['source'],'title'=>$item['title']??''];
            $metadata=['profile_voice'=>vp3_profile_browser_voice_marker_v1($call,(int)$map['step_number']),'source_dependencies'=>$deps,'sources'=>$sources,'answer_mode'=>$generated['answer_mode'],
                'handoff_turn_id'=>(int)$turn['id'],'visitor_message_id'=>(int)$map['visitor_message_id'],'profile_handoff'=>['contract'=>VP3_PROFILE_HANDOFF_PA3,'turn_id'=>(int)$turn['id'],'visitor_message_id'=>(int)$map['visitor_message_id']]];
            $json=json_encode($metadata,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(strlen($json)>65536)throw new RuntimeException('Profile voice provenance is too large.');
            $pdo->prepare("INSERT INTO profile_agent_messages(conversation_id,sender_type,sender_user_id,message,context_json,created_at) VALUES(?,'agent',NULL,?,?,?)")->execute([(int)$call['conversation_id'],$answer,$json,vp3_profile_handoff_date_pa3()]);$mid=(int)$pdo->lastInsertId();
            if(function_exists('vp3_profile_attention_message_sent_pa4b'))vp3_profile_attention_message_sent_pa4b($pdo,$ctx['conversation'],$mid);
            $pdo->prepare('UPDATE profile_agent_conversations SET last_message_at=NOW(),updated_at=NOW() WHERE id=? AND owner_user_id=?')->execute([(int)$call['conversation_id'],(int)$call['owner_user_id']]);
            vp3_profile_browser_voice_fence_v1($pdo,$call,$map,$turn,$claim,$context,$historySources);
            $pdo->prepare("UPDATE profile_agent_handoff_turns_pa3 SET state='replied',version=version+1,answer_message_id=?,execution_lease_token='',last_error_class='',updated_at=? WHERE id=? AND owner_user_id=?")->execute([$mid,vp3_profile_handoff_date_pa3(),(int)$turn['id'],(int)$call['owner_user_id']]);
            agent_job_record_result_v1900($pdo,$ctx['owner_user'],(int)$turn['run_id'],(int)$turn['action_id'],(string)$claim['lease_token'],'profile-turn:'.$turn['id'].':reply',true,'Profile voice reply saved.', ['turn_id'=>(int)$turn['id'],'conversation_id'=>(int)$call['conversation_id'],'visitor_message_id'=>(int)$map['visitor_message_id'],'answer_message_id'=>$mid],'',false);
            $pdo->prepare("UPDATE profile_browser_voice_turns_v1 SET state='answered',answer_message_id=?,source_dependencies_json=?,completed_at_ms=? WHERE call_id=? AND step_number=? AND state='processing'")->execute([$mid,json_encode($deps,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),vp3_profile_browser_phone_now_v1(),$call['public_id'],(int)$map['step_number']]);
            $spoken=mb_strimwidth($answer,0,900,'…');if($spoken!==$answer)$spoken.=' The full answer is in your Profile conversation.';
            vp3_profile_browser_voice_phone_result_v1($pdo,$call,$map,$spoken);
            if(function_exists('vp3_profile_projection_oblige_turn_pa4b'))vp3_profile_projection_oblige_turn_pa4b($pdo,(int)$call['owner_user_id'],(int)$turn['id'],$mid);
            $published=vp3_profile_handoff_row_pa3($pdo,(int)$turn['id'],true);
            if(!$published||(int)$published['version']!==(int)$turn['version']+1||(int)$published['answer_message_id']!==$mid)vp3_profile_agent_public_unavailable_v1();
            vp3_profile_browser_voice_answer_authority_v1($pdo,$call,vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],(int)$map['step_number'],true));
        });
    }catch(Throwable $error){
        // Publication rolls back before recovery; a retry never reruns inference.
        if($new){
            try{vp3_profile_handoff_atomic_pa3($pdo,function()use($pdo,$call,$step){
                vp3_profile_browser_phone_owner_lock_v1($pdo,(int)$call['owner_user_id'],false);$map=vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],$step,true);
                if(!$map||$map['state']!=='processing')return;
                try{
                    $freshCall=vp3_profile_browser_phone_row_v1($pdo,$call['public_id'],true);
                    $ending=$freshCall&&(vp3_profile_browser_phone_terminal_v1($freshCall['state'])||$freshCall['end_requested_ms']!==null||vp3_profile_browser_phone_now_v1()>(int)$freshCall['created_ms']+600000);
                    // Ending media withdraws speech authority, not the already
                    // saved question. Current Profile authority can still submit it.
                    $ctx=vp3_profile_browser_voice_context_v1($pdo,$call,!$ending);$policy=vp3_profile_response_settings_v1($pdo,(int)$call['owner_user_id'],true);
                    vp3_profile_browser_voice_submit_v1($pdo,$call,$map,$ctx,$policy['mode']==='user_responses'?'user_responses':'service_unavailable');
                }
                catch(VP3ProfileAgentPublicException|VP3ProfileBrowserPhoneException|VP3ProfileCallException|VP3ProfileResponseException|VP3ProfileHandoffException){vp3_profile_browser_voice_suppress_v1($pdo,$call,$map);}
            });}catch(Throwable){/* The exact saved step remains recoverable at terminal settlement. */}
        }
        $map=vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],$step);
        if(!$map)return ['accepted'=>false,'reason'=>'profile_voice_unavailable'];
    }
    $map=vp3_profile_browser_voice_row_v1($pdo,$call['public_id'],$step);
    return $map?vp3_profile_browser_voice_replay_v1($pdo,$call,$map,$callback):['accepted'=>false,'reason'=>'profile_voice_unavailable'];
}

/** Public Profile identity, never the separately assigned private Phone agent. */
function vp3_profile_browser_voice_greeting_v1(PDO $pdo,array $call): string
{
    $line=vp3_profile_browser_phone_authority_v1($pdo,$call);$profile=$line['profile'];
    $q=$pdo->prepare('SELECT display_name FROM user_agents WHERE id=? AND owner_user_id=? AND is_active=1');$q->execute([(int)$call['profile_agent_id'],(int)$call['owner_user_id']]);$name=trim((string)$q->fetchColumn());
    if($name==='')vp3_profile_agent_public_unavailable_v1();
    return 'Hello. I am '.mb_strimwidth($name,0,120,'…').', this Profile’s AI assistant. You can continue your Profile conversation here. How can I help?';
}
