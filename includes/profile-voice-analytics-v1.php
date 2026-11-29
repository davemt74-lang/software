<?php
declare(strict_types=1);

/** Browser-phone receipt evidence is deliberately separate from native media-call totals. */
const VP3_PROFILE_VOICE_ANALYTICS_V1='vp3.profile-voice-analytics.v1';

function vp3_profile_voice_analytics_catalog_v1(): array
{
    return [
        'browser_calls_requested'=>['count','Browser phone calls requested','Distinct Profile browser calls with an exact prepared receipt recorded in this period. A request is not proof of connection.'],
        'browser_calls_connected'=>['count','Browser phone calls connected','Distinct calls with verified same-parent provider connection evidence. SDK readiness, ringing and routing alone do not count.'],
        'browser_calls_owner_answered'=>['count','Browser phone calls answered by the owner','Distinct calls with verified owner-leg answer evidence; Agent routing and voicemail are separate.'],
        'browser_calls_agent_routed'=>['count','Browser phone calls routed to the Agent','Distinct calls with a verified Agent-route receipt. Routing does not prove that an answer was spoken or heard.'],
        'browser_calls_voicemail_routed'=>['count','Browser phone calls routed to voicemail','Distinct calls with a verified voicemail-route receipt. Routing is not a saved-recording count.'],
        'browser_calls_terminal'=>['count','Browser phone calls finished or stopped','Distinct calls with an immutable completed, busy, no-answer, failed, canceled or expired receipt.'],
        'browser_calls_completed'=>['count','Completed browser phone calls','Distinct calls whose terminal receipt is completed. Completion does not imply an owner answer.'],
        'browser_calls_unsuccessful'=>['count','Unanswered or stopped browser phone calls','Distinct terminal receipts classified as busy, no answer, failed, canceled or expired.'],
        'browser_call_seconds'=>['seconds','Recorded browser phone seconds','Sum of duration seconds in verified terminal receipts. This is provider-reported call duration, not owner speaking time.'],
    ];
}

function vp3_profile_voice_analytics_empty_v1(string $reason='storage_unconfigured'): array
{
    $metrics=[];
    foreach(vp3_profile_voice_analytics_catalog_v1() as $key=>[$unit,$label,$definition])$metrics[]=vp3_profile_analytics_metric_v1(
        $key,'browser_voice',$label,$unit,$definition,vp3_profile_analytics_point_v1(null,'unavailable',$reason),vp3_profile_analytics_point_v1(null,'unavailable',$reason));
    $side=['coverage'=>'unavailable','reason'=>$reason,'unverified_calls'=>null,'terminal_states'=>[]];
    return ['activity'=>['contract'=>VP3_PROFILE_VOICE_ANALYTICS_V1,'record_scope'=>'profile_browser_phone_events',
        'clock'=>'server_receipt_utc','coverage'=>'unavailable','reason'=>$reason,'metrics'=>$metrics,'current'=>$side,'previous'=>$side],'evidence'=>[]];
}

function vp3_profile_voice_analytics_call_valid_v1(array $call,array $history,int $owner,?PDO $pdo=null): bool
{
    $cid=(int)$call['conversation_id'];$conversation=$history['conversations'][$cid]??null;$binding=$history['valid'][$cid]??null;
    $session=$history['sessions'][(int)$call['profile_session_id']]??null;
    $receipt=$history['messages'][(int)($call['receipt_message_id']??0)]??null;
    $meta=$receipt?vp3_profile_analytics_json_v1($receipt['context_json']??null):null;
    return (int)$call['owner_user_id']===$owner&&preg_match('/\A[a-f0-9]{32}\z/D',(string)$call['public_id'])===1
        &&$conversation&&$binding&&$session&&$receipt&&$receipt['sender_type']==='receipt'&&empty($receipt['sender_user_id'])
        &&(int)$receipt['conversation_id']===$cid&&($meta['contract']??null)==='vp3.profile-browser-phone.v1'&&($meta['call_id']??null)===$call['public_id']
        &&(int)$call['profile_agent_id']===(int)$conversation['profile_agent_id']&&(int)$call['profile_session_id']===(int)$conversation['profile_session_id']
        &&(int)$call['visitor_user_id']===(int)$binding['visitor_user_id']
        &&vp3_profile_analytics_saved_credential_v1($pdo,$conversation,$binding,(string)$call['credential_hash'],vp3_profile_analytics_epoch_v1($call['created_ms']??null),(string)($call['visitor_auth_revision']??''))
        &&hash_equals(hash('sha256',(string)$session['session_key']),(string)$call['session_fingerprint']);
}

/** Immutable event timestamps are server receipt clocks, never reconstructed carrier timestamps. */
function vp3_profile_voice_analytics_v1(PDO $pdo,int $owner,array $window,array $history,int $now): array
{
    $out=vp3_profile_voice_analytics_empty_v1();
    if(!vp3_profile_analytics_tables_v1($pdo,['profile_browser_phone_calls_v1','profile_browser_phone_events_v1']))return $out;
    $calls=vp3_profile_analytics_rows_v1($pdo,'SELECT public_id,owner_user_id,profile_agent_id,profile_session_id,visitor_user_id,conversation_id,credential_hash,visitor_auth_revision,session_fingerprint,state,created_ms,ended_ms,receipt_message_id FROM profile_browser_phone_calls_v1 WHERE owner_user_id=? ORDER BY created_ms,public_id LIMIT 10001',[$owner],true);
    $events=vp3_profile_analytics_rows_v1($pdo,'SELECT * FROM profile_browser_phone_events_v1 WHERE owner_user_id=? ORDER BY recorded_at_ms,call_id,event_key LIMIT 80001',[$owner],true);
    $truncated=count($calls)>10000||count($events)>80000;$calls=array_slice($calls,0,10000);$events=array_slice($events,0,80000);
    $byCall=[];foreach($events as $event)$byCall[(string)$event['call_id']][]=$event;
    $catalog=vp3_profile_voice_analytics_catalog_v1();$counts=$gaps=$unknown=$terminal=[];
    $states=['completed','busy','no_answer','failed','canceled','expired'];
    foreach(['current','previous'] as $side){$counts[$side]=array_fill_keys(array_keys($catalog),0);$gaps[$side]=$truncated;$unknown[$side]=[];$terminal[$side]=array_fill_keys($states,0);}
    $mark=static function(string $id,?int $from,?int $to)use(&$gaps,&$unknown,$window):void{
        foreach(['current','previous'] as $side){$w=$side==='current'?$window:$window['previous'];
            if($from===null||$to===null||($from<$w['to_utc_ms']&&$to>=$w['from_utc_ms'])){$gaps[$side]=true;$unknown[$side][$id]=true;}}
    };
    $callIds=[];
    foreach($calls as $call){
        $id=(string)$call['public_id'];$callIds[$id]=true;$created=vp3_profile_analytics_epoch_v1($call['created_ms']??null);
        $ended=vp3_profile_analytics_epoch_v1($call['ended_ms']??null);$rows=$byCall[$id]??[];
        if(!vp3_profile_voice_analytics_call_valid_v1($call,$history,$owner,$pdo)||$created===null||$created>$now){$mark($id,$created,$ended??$window['to_utc_ms']);continue;}
        $known=[];$bad=false;
        foreach($rows as $row){
            $kind=(string)$row['event_kind'];$at=vp3_profile_analytics_epoch_v1($row['recorded_at_ms']??null);
            if((int)$row['owner_user_id']!==$owner||(int)$row['conversation_id']!==(int)$call['conversation_id']
                ||($row['event_key']??null)!==$kind||isset($known[$kind])||$at===null||$at<$created||$at>$now
                ||!in_array($kind,['prepared','connected','owner_ringing','owner_answered','agent_routed','voicemail_routed','terminal'],true)
                ||!in_array($row['route_kind'],['pending','owner','agent','voicemail'],true)
                ||!in_array($row['call_state'],['prepared','dialing','ringing','answered',...$states],true)){$bad=true;continue;}
            if(($kind==='prepared'&&($row['call_state']!=='prepared'||$row['route_kind']!=='pending'))
                ||($kind==='owner_answered'&&$row['route_kind']!=='owner')
                ||($kind==='agent_routed'&&$row['route_kind']!=='agent')||($kind==='voicemail_routed'&&$row['route_kind']!=='voicemail')
                ||($kind==='terminal'&&(!in_array($row['call_state'],$states,true)||!preg_match('/\A[0-9]{1,6}\z/D',(string)$row['duration_seconds'])||(int)$row['duration_seconds']>86400))){$bad=true;continue;}
            $row['_at']=$at;$known[$kind]=$row;
        }
        // There is no historical backfill. Legacy/missing receipts are unknown,
        // even when the mutable call row happens to contain a plausible status.
        if(!isset($known['prepared'])||$bad||(in_array($call['state'],$states,true)&&!isset($known['terminal'])))$mark($id,$created,$ended??$window['to_utc_ms']);
        if(!isset($known['prepared']))continue;
        foreach($known as $kind=>$row){
            $side=vp3_profile_analytics_window_key_v1($row['_at'],$window);if($side===null)continue;
            $key=match($kind){'prepared'=>'browser_calls_requested','connected'=>'browser_calls_connected','owner_answered'=>'browser_calls_owner_answered',
                'agent_routed'=>'browser_calls_agent_routed','voicemail_routed'=>'browser_calls_voicemail_routed','terminal'=>'browser_calls_terminal',default=>null};
            if($key===null)continue;$counts[$side][$key]++;
            if($kind==='terminal'){$terminal[$side][$row['call_state']]++;$counts[$side][$row['call_state']==='completed'?'browser_calls_completed':'browser_calls_unsuccessful']++;
                $counts[$side]['browser_call_seconds']+=(int)$row['duration_seconds'];}
            $out['evidence'][]=['browser_phone',$id,(int)$call['conversation_id'],$kind,$row['_at'],$row['call_state'],$row['route_kind'],(int)$row['duration_seconds']];
        }
    }
    foreach($byCall as $id=>$rows)if(!isset($callIds[$id]))foreach($rows as $row){$at=vp3_profile_analytics_epoch_v1($row['recorded_at_ms']??null);$mark($id,$at,$at);}
    $activity=$out['activity'];$activity['coverage']=in_array(true,$gaps,true)?'partial':'complete';$activity['reason']=$activity['coverage']==='complete'?'complete':'source_proof_incomplete';$activity['metrics']=[];
    foreach(['current','previous'] as $side)$activity[$side]=['coverage'=>$gaps[$side]?'partial':'complete','reason'=>$gaps[$side]?'source_proof_incomplete':'complete',
        'unverified_calls'=>count($unknown[$side]),'terminal_states'=>array_map(static fn(string $state):array=>['state'=>$state,'count'=>$terminal[$side][$state]],$states)];
    foreach($catalog as $key=>[$unit,$label,$definition]){$points=[];foreach(['current','previous'] as $side)$points[$side]=vp3_profile_analytics_point_v1($counts[$side][$key],$gaps[$side]?'partial':'complete',$gaps[$side]?'source_proof_incomplete':'complete');
        $activity['metrics'][]=vp3_profile_analytics_metric_v1($key,'browser_voice',$label,$unit,$definition,$points['current'],$points['previous']);}
    $out['activity']=$activity;return $out;
}
