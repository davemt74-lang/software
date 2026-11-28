<?php
declare(strict_types=1);

const VP3_PROFILE_RESPONSE_TARGET_ANALYTICS_V1='vp3.profile-response-target-analytics.v1';

function vp3_profile_response_target_catalog_v1(): array
{
    return [
        'owner_answers_with_target'=>['count','Answered cycles with a response target','Verified owner answers in this period whose exact waiting-cycle receipt contains a positive frozen response target.'],
        'owner_answers_within_target'=>['count','Owner answers within target','Verified owner answers at or before the due time frozen in their exact submission receipt. Equality is on time.'],
        'owner_answers_after_target'=>['count','Owner answers after target','Verified owner answers after the due time frozen in their exact submission receipt. Reminder edits do not move this target.'],
        'owner_answers_target_off'=>['count','Owner answers with target off','Verified owner answers whose exact submission receipt explicitly recorded a disabled target. Legacy missing targets are not treated as off.'],
        'owner_answers_target_unknown'=>['count','Owner answers with unknown target evidence','Verified owner answers for which the exact submission-cycle target cannot be proved. These answers are excluded from target attainment.'],
    ];
}

function vp3_profile_response_target_current_catalog_v1(): array
{
    return ['waiting_with_target'=>'Waiting questions with a target','overdue_now'=>'Overdue questions now',
        'waiting_target_off'=>'Waiting questions with target off','waiting_target_unknown'=>'Waiting questions with unknown target',
        'reminders_scheduled'=>'Scheduled question reminders','reminders_due'=>'Question reminders due now'];
}

function vp3_profile_response_targets_empty_v1(string $reason='storage_unconfigured'): array
{
    $metrics=[];foreach(vp3_profile_response_target_catalog_v1() as $key=>[$unit,$label,$definition])$metrics[]=vp3_profile_analytics_metric_v1($key,'owner_response_targets',$label,$unit,$definition,
        vp3_profile_analytics_point_v1(null,'unavailable',$reason),vp3_profile_analytics_point_v1(null,'unavailable',$reason));
    $current=[];foreach(vp3_profile_response_target_current_catalog_v1() as $key=>$label)$current[]=['key'=>$key,'label'=>$label]+vp3_profile_analytics_point_v1(null,'unavailable',$reason);
    $side=['coverage'=>'unavailable','reason'=>$reason,'answered_cycles'=>null];
    return ['activity'=>['contract'=>VP3_PROFILE_RESPONSE_TARGET_ANALYTICS_V1,'record_scope'=>'verified_owner_reply_cycles','coverage'=>'unavailable','reason'=>$reason,
        'metrics'=>$metrics,'current'=>$side,'previous'=>$side],
        'backlog'=>['contract'=>VP3_PROFILE_RESPONSE_TARGET_ANALYTICS_V1,'coverage'=>'unavailable','reason'=>$reason,'metrics'=>$current,'overdue'=>[],'truncated'=>false],
        'evidence'=>[]];
}

/** Only immutable receipt metadata proves a response target; present-day settings never do. */
function vp3_profile_response_target_snapshot_v1(array $context): ?array
{
    $target=$context['response_target']??null;
    if(!is_array($target)||($target['contract']??null)!=='vp3.profile-response-target.v1'||!is_int($target['seconds']??null)
        ||($target['seconds']!==0&&($target['seconds']<60||$target['seconds']>604800))||!is_int($target['started_at_ms']??null)
        ||vp3_profile_analytics_epoch_v1($target['started_at_ms'])===null||($context['submitted_at_ms']??null)!==$target['started_at_ms'])return null;
    $due=$target['seconds']===0?null:$target['started_at_ms']+$target['seconds']*1000;
    if(!array_key_exists('due_at_ms',$target)||$target['due_at_ms']!==$due||($due!==null&&vp3_profile_analytics_epoch_v1($due)===null))return null;
    return $target;
}

/** Called with the request reader's authorized native rows and immutable receipt/operation evidence. */
function vp3_profile_response_targets_analytics_v1(PDO $pdo,int $owner,array $window,array $history,array $turns,array $ops,
    array $requests,array $receipts,array $validIds,int $now,bool $truncated=false): array
{
    $out=vp3_profile_response_targets_empty_v1();
    if(!function_exists('vp3_profile_response_followthrough_ready_v1')||!vp3_profile_response_followthrough_ready_v1($pdo))return $out;
    $byId=[];foreach($requests as $row)$byId[(int)$row['id']]=$row;
    $catalog=vp3_profile_response_target_catalog_v1();$counts=$gaps=$cycles=[];$provedReplies=[];
    foreach(['current','previous'] as $side){$counts[$side]=array_fill_keys(array_keys($catalog),0);$gaps[$side]=$truncated;$cycles[$side]=0;}
    $unknown=static function(?int $at)use(&$counts,&$gaps,&$cycles,$window):void{
        $side=vp3_profile_analytics_window_key_v1($at,$window);if($side===null){if($at===null)$gaps['current']=$gaps['previous']=true;return;}
        $gaps[$side]=true;$counts[$side]['owner_answers_target_unknown']++;$cycles[$side]++;
    };
    $incomplete=static function(?int $at)use(&$gaps,$window):void{
        $side=vp3_profile_analytics_window_key_v1($at,$window);if($side!==null)$gaps[$side]=true;elseif($at===null)$gaps['current']=$gaps['previous']=true;
    };
    foreach($history['messages'] as $message){
        if($message['sender_type']!=='owner'||(int)($message['sender_user_id']??0)!==$owner)continue;
        $meta=vp3_profile_analytics_json_v1($message['context_json']??null);$resolution=$meta['profile_owner_request_resolution']??null;
        if(!is_array($resolution))continue;
        $at=vp3_profile_analytics_epoch_v1($resolution['answered_at_ms']??null);
        $list=$resolution['requests']??null;$listValid=is_array($list)&&array_is_list($list)&&count($list)<=1000;
        $valid=($resolution['contract']??null)==='vp3.profile-owner-resolution.v1'&&$at!==null&&$at<=$now&&$listValid;
        if(!$valid)$incomplete($at);
        $bindings=[];
        if($listValid)foreach($list as $binding){
            $id=is_array($binding)&&is_int($binding['request_id']??null)?$binding['request_id']:0;
            if($id<1){$incomplete($at);continue;}$bindings[$id][]=$binding;
        }
        foreach($bindings as $id=>$candidates){
            $request=$byId[$id]??null;$mid=(int)$message['id'];
            if(!$request||!isset($validIds[$id])||(int)$request['conversation_id']!==(int)$message['conversation_id']){$incomplete($at);continue;}
            $reply=vp3_profile_response_analytics_reply_v1(array_replace($request,['reply_message_id'=>$mid]),$history,$turns,$ops,$owner);
            if(!$reply||$reply['at']>$now){$incomplete($at);continue;}
            // One real owner reply can settle this request only once. Corrupt,
            // duplicated or missing cycle bindings yield one verified unknown,
            // never an extra answer inferred from the malformed metadata.
            $provedReplies[$id.':'.$mid]=true;$replyAt=$reply['at'];$binding=$candidates[0];
            if(!$valid||$at!==$replyAt||count($candidates)!==1||!is_int($binding['receipt_message_id']??null)
                ||!is_int($binding['submission_revision']??null)||$binding['submission_revision']<1){$unknown($replyAt);continue;}
            $matches=[];
            foreach($receipts[$id]??[] as $receipt){$ctx=$receipt['context'];$row=$receipt['row'];
                if((int)$row['id']===$binding['receipt_message_id']&&(int)$row['conversation_id']===(int)$request['conversation_id']
                    &&empty($row['sender_user_id'])&&(int)$row['id']>(int)$request['visitor_message_id']
                    &&($ctx['visitor_message_id']??null)===(int)$request['visitor_message_id']&&($ctx['revision']??null)===$binding['submission_revision'])$matches[]=$ctx;}
            $target=count($matches)===1?vp3_profile_response_target_snapshot_v1($matches[0]):null;
            if(!$target||$target['started_at_ms']<(int)$request['created_at_ms']||$target['started_at_ms']>$at){$unknown($replyAt);continue;}
            $side=vp3_profile_analytics_window_key_v1($at,$window);if($side===null)continue;$cycles[$side]++;
            if($target['seconds']===0)$counts[$side]['owner_answers_target_off']++;
            else{$counts[$side]['owner_answers_with_target']++;$counts[$side][$at<=$target['due_at_ms']?'owner_answers_within_target':'owner_answers_after_target']++;}
            $out['evidence'][]=['owner_target_answer',$id,$binding['receipt_message_id'],$binding['submission_revision'],$mid,$at,$target];
        }
    }
    // Older replies still contribute an explicit unknown count, never a guessed
    // target copied from the owner's current preference or a later re-submission.
    foreach($requests as $request){$id=(int)$request['id'];$mid=(int)($request['reply_message_id']??0);
        if(!isset($validIds[$id])||$request['status']!=='answered'||isset($provedReplies[$id.':'.$mid]))continue;
        $reply=vp3_profile_response_analytics_reply_v1($request,$history,$turns,$ops,$owner);if($reply&&$reply['at']<=$now)$unknown($reply['at']);
    }
    $activity=$out['activity'];$activity['coverage']=in_array(true,$gaps,true)?'partial':'complete';$activity['reason']=$activity['coverage']==='complete'?'complete':'source_proof_incomplete';$activity['metrics']=[];
    foreach(['current','previous'] as $side)$activity[$side]=['coverage'=>$gaps[$side]?'partial':'complete','reason'=>$gaps[$side]?'source_proof_incomplete':'complete','answered_cycles'=>$cycles[$side]];
    foreach($catalog as $key=>[$unit,$label,$definition]){$points=[];foreach(['current','previous'] as $side)$points[$side]=vp3_profile_analytics_point_v1($counts[$side][$key],$gaps[$side]?'partial':'complete',$gaps[$side]?'source_proof_incomplete':'complete');
        $activity['metrics'][]=vp3_profile_analytics_metric_v1($key,'owner_response_targets',$label,$unit,$definition,$points['current'],$points['previous']);}
    $current=array_fill_keys(array_keys(vp3_profile_response_target_current_catalog_v1()),0);$overdue=[];$partial=$truncated;
    foreach($requests as $row){if($row['status']!=='waiting')continue;$id=(int)$row['id'];
        if(!isset($validIds[$id])){$current['waiting_target_unknown']++;$partial=true;continue;}
        $projection=vp3_profile_response_followthrough_projection_row_v1($row,$now);$matches=[];
        // A real owner reminder can be scheduled for a legacy request whose
        // original response target was never captured. Count the current
        // schedule independently; it supplies no historical target evidence.
        if($projection['remind_at_ms']!==null&&vp3_profile_analytics_epoch_v1($projection['remind_at_ms'])!==null){
            $current['reminders_scheduled']++;if($projection['reminder_due']===true)$current['reminders_due']++;
        }
        foreach($receipts[$id]??[] as $receipt)if((int)$receipt['row']['id']===(int)$row['receipt_message_id'])$matches[]=$receipt['context'];
        $snapshot=count($matches)===1?vp3_profile_response_target_snapshot_v1($matches[0]):null;
        if(!$snapshot||$projection['target_seconds']!==$snapshot['seconds']||$projection['waiting_since_ms']!==$snapshot['started_at_ms']||$projection['due_at_ms']!==$snapshot['due_at_ms']){
            $current['waiting_target_unknown']++;$partial=true;continue;}
        if($snapshot['seconds']===0)$current['waiting_target_off']++;
        else{$current['waiting_with_target']++;if($projection['overdue']===true){$current['overdue_now']++;$message=$history['messages'][(int)$row['visitor_message_id']];
            $overdue[]=['request_id'=>$id,'conversation_id'=>(int)$row['conversation_id'],'visitor_message_id'=>(int)$row['visitor_message_id'],
                'question_excerpt'=>vp3_profile_response_analytics_text_v1($message['message']),'due_at_ms'=>$snapshot['due_at_ms'],'overdue_seconds'=>($now-$snapshot['due_at_ms'])/1000];}}
    }
    usort($overdue,static fn(array $a,array $b):int=>[$a['due_at_ms'],$a['request_id']]<=>[$b['due_at_ms'],$b['request_id']]);
    $metrics=[];foreach(vp3_profile_response_target_current_catalog_v1() as $key=>$label)$metrics[]=['key'=>$key,'label'=>$label]+vp3_profile_analytics_point_v1($current[$key],$partial?'partial':'complete',$partial?'source_proof_incomplete':'complete');
    $out['activity']=$activity;$out['backlog']=['contract'=>VP3_PROFILE_RESPONSE_TARGET_ANALYTICS_V1,'coverage'=>$partial?'partial':'complete','reason'=>$partial?'source_proof_incomplete':'complete',
        'metrics'=>$metrics,'overdue'=>array_slice($overdue,0,10),'truncated'=>count($overdue)>10||$truncated];return $out;
}
