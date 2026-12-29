<?php
declare(strict_types=1);
require_once __DIR__.'/agent-specialist-catalog-v1.php';

/** Scheduled and foreground pumps use the same age rule for every specialist
 * and OB1. Age is never authority to bypass a pause, lease or retry date. */
const VP3_AGENT_PICKUP_SECONDS_V1=120;

function vp3_agent_protocol_roles_v1():array
{
    return [...array_keys(vp3_specialist_catalog_v1()),'ob1'];
}

/** Called inside the original producer transaction, after live permission
 * and source checks and before acknowledging a result or waking either push
 * channel. A lost/misdirected insert must roll back its source checkpoint. */
function vp3_agent_protocol_post_v1(PDO $db,int $owner,int $agent,int $chat,int $mid,array $context):void
{
    if($owner<1||$agent<0||$chat<1||$mid<1||empty($context['source']))
        throw new RuntimeException('Missing private Chat receipt.',503);
    $q=$db->prepare("SELECT c.*,m.context_json AS saved_context FROM chat_messages m
        JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE m.id=? AND m.conversation_id=? AND c.user_id=? AND m.role='assistant' AND m.user_id IS NULL");
    $q->execute([$mid,$chat,$owner]);
    $saved=$q->fetch(PDO::FETCH_ASSOC);
    // Compare the persisted representation. JSON numeric and list types can
    // differ from the original PHP values. Do not log or export the payload.
    if(!$saved||(int)($saved['user_agent_id']??0)!==$agent||!empty($saved['is_shared'])
        ||!empty($saved['team_workspace_id'])||!empty($saved['artist_workspace_id'])
        ||json_decode((string)$saved['saved_context'],true)!==json_decode(json_encode($context,JSON_THROW_ON_ERROR),true))
        throw new RuntimeException('Private Chat receipt did not match the intended post.',503);
}

/** A timing detail for an existing gate. No message or user-provided data. */
function vp3_agent_protocol_hold_v1(array $result):?array
{
    if(($result['initiative_delivery']??'')!=='pending'||($result['initiative_delivery_reason']??'')!=='question_spacing')return null;
    $hold=$result['initiative_question_hold']??null;
    if(!in_array($hold['reason']??null,['quiet','composing','voice_playback','voice_turn','voice_preview','chat_request','question_spacing'],true)
        ||!is_int($hold['next']??null)||$hold['next']<1||$hold['next']>4102444800)return null;
    $safe=['reason'=>$hold['reason'],'next'=>$hold['next']];
    foreach(['quiet','composing','voice_playback','voice_turn','voice_preview','chat_request','question_spacing'] as $reason){
        $at=$hold['active'][$reason]??null;
        if(is_int($at)&&$at>0&&$at<=$hold['next'])$safe['active'][$reason]=$at;
    }
    return $safe;
}

function vp3_agent_protocol_hold_next_v1(array $result):int
{
    return vp3_agent_protocol_hold_v1($result)['next']??0;
}

/** No provider or model strings cross the diagnostic boundary. */
function vp3_agent_protocol_reason_v1(array $result):?string
{
    if($hold=vp3_agent_protocol_hold_v1($result))return $hold['reason'];
    $reason=$result['initiative_delivery_reason']??null;
    return in_array($reason,['private','native_presentation','duplicate','question_spacing','transcript_history',
        'transcript_pacing','specialist_report','result_unavailable','meeting_changed','source_changed',
        'policy_changed','delivery_held'],true)?$reason:null;
}

/** Fast, read-only recovery for the dashboard. Use the same committed review
 * records and decision receipts as the worker. Never turn a queue entry,
 * successful HTTP request, or push acceptance into evidence of a Chat post. */
function vp3_agent_protocol_checkpoint_v1(PDO $db,array $user,array $policy,array $timeline,int $now):array
{
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $agent=vp3_initiative_binding_agent_v1($policy);
    if(empty($policy['enabled'])||empty($policy['conversation_id'])||empty($policy['revision']))return [];
    $state=vp3_review_load_v2($db,(int)$user['id'],$agent);
    if(($state['binding_revision']??null)!==$policy['revision'])$state=[];
    $access=vp3_specialist_cycle_access_v1($db,$user);
    $runs=[];
    foreach($timeline as $entry){
        if(is_string($entry['specialist']??null))$runs[$entry['specialist']]??=$entry;
    }
    $out=[];
    foreach(vp3_agent_protocol_roles_v1() as $id){
        $row=$state['specialists'][$id]??null;
        $run=$runs[$id]??null;
        $facts=['phase'=>'unobserved'];
        if($id!=='ob1'){
            $permission=$access[$id]??[];
            if(empty($permission['allowed'])){
                $out[$id]=['phase'=>in_array($permission['reason']??null,['on_request','on_request_only'],true)
                    ?'on_request':'paused'];
                continue;
            }
            if(isset($state['invalid'][$id]))$facts=['phase'=>'invalid'];
            if($row&&$row['stamp']===vp3_specialist_runtime_stamp_v1($permission)){
                $review=vp3_specialist_review_facts_v1($row,$now);
                $facts=array_intersect_key($review,array_flip(['phase','attempt_epoch','checked_epoch','findings','eligible_epoch',
                    'worker_wait_seconds','handoff','reader_fault','queue_fault','coordination_fault']));
                $facts['coverage']=$row['coverage'];
                if(isset($review['reflection']))$facts['reason']=$review['reflection']['reason'];
            }
        }
        if($run){
            $facts['run_id']=$run['run_id'];
            $facts['run_state']=$run['state'];
            if(isset($run['waiting_seconds']))$facts['waiting_seconds']=$run['waiting_seconds'];
            if(isset($run['due_at']))$facts['retry_at']=$run['due_at'];
            if($id==='ob1')$facts['phase']=match($run['state']){
                'executing'=>'coordinating','completed'=>!empty($run['receipt'])?'reviewed':'unverified',
                'approved','queued'=>'queued','failed'=>'failed',default=>'paused',
            };
            if(!empty($run['receipt'])){
                $facts+=array_intersect_key($run,array_flip(['delivery','delivery_reason','message_id','posted_at','finished_at']));
            }
        }
        $out[$id]=$facts;
    }
    return $out;
}
