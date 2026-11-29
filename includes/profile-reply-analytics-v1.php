<?php
declare(strict_types=1);

require_once __DIR__.'/profile-visitor-replies-v1.php';

const VP3_PROFILE_REPLY_ANALYTICS_V1='vp3.profile-reply-analytics.v1';
function vp3_profile_reply_analytics_catalog_v1(): array
{
    return [
        'reply_messages_saved'=>['count','Tracked owner replies saved','Distinct committed owner reply messages saved in this period with a verified reply-evidence record. Historical replies without such a record are outside this measure.'],
        'reply_notifications_queued'=>['count','Reply notifications queued','Tracked reply messages whose first notification queue receipt occurred in this period. Queued does not mean sent, delivered or viewed.'],
        'reply_notifications_sent'=>['count','Reply notifications sent','Tracked reply messages whose first verified sending receipt occurred in this period. Email server acceptance or a durable account notification is not proof of delivery or viewing.'],
        'reply_notifications_failed'=>['count','Reply notification failures','Tracked reply messages whose first verified notification failure occurred in this period. An uncertain sending outcome is not counted as a failure.'],
        'reply_messages_viewed'=>['count','Owner replies viewed','Tracked owner replies first acknowledged as displayed in the visitor’s visible chat during this period. Notification sending, return-link access and background polling do not count as viewed.'],
        'reply_messages_unviewed_at_period_end'=>['count','Replies without viewed confirmation at period end','Tracked owner replies saved during this period with no viewed acknowledgement before its fixed end. A later viewed event does not rewrite this historical count.'],
        'median_reply_view_seconds'=>['seconds','Median saved-to-viewed delay','Median seconds from committed owner reply to its first verified viewed acknowledgement, among replies first viewed in this period. Unviewed replies are not timing samples.'],
        'resumed_conversations'=>['count','Conversations with a visitor reply','Distinct conversations with a committed visitor message following a tracked owner reply in this period. Uses the visitor reply event time; several owner replies followed by the same visitor message count as one conversation.'],
    ];
}
function vp3_profile_reply_analytics_empty_v1(string $reason='storage_unconfigured'): array
{
    $metrics=[];foreach(vp3_profile_reply_analytics_catalog_v1() as $key=>[$unit,$label,$definition])
        $metrics[]=vp3_profile_analytics_metric_v1($key,'reply_delivery',$label,$unit,$definition,
            vp3_profile_analytics_point_v1(null,'unavailable',$reason),vp3_profile_analytics_point_v1(null,'unavailable',$reason));
    $side=['coverage'=>'unavailable','reason'=>$reason,'view_sample_size'=>null,'resumed'=>[],'resumed_truncated'=>false];
    return ['activity'=>['contract'=>VP3_PROFILE_REPLY_ANALYTICS_V1,'coverage'=>'unavailable','reason'=>$reason,
        'record_scope'=>'recorded_owner_reply_evidence','clock'=>'server_receipt_utc','metrics'=>$metrics,'current'=>$side,'previous'=>$side],
        'backlog'=>['contract'=>VP3_PROFILE_REPLY_ANALYTICS_V1,'coverage'=>'unavailable','reason'=>$reason,
            'unviewed_count'=>null,'observed_unviewed_count'=>null,'failed_count'=>null,'observed_failed_count'=>null,
            'unknown_count'=>null,'source_truncated'=>false,'oldest_unviewed'=>[],'failed'=>[],'unviewed_truncated'=>false,'failed_truncated'=>false],
        'evidence'=>[]];
}
/** The source adapter already proves immutable native binding, owner sender, and message hash. */
function vp3_profile_reply_analytics_evidence_v1(mixed $row,int $observed): ?array
{
    if(!is_array($row)||($row['contract']??null)!=='vp3.profile-reply-evidence.v1'||($row['available']??null)!==true
        ||!is_int($row['message_id']??null)||$row['message_id']<1||!is_int($row['conversation_id']??null)||$row['conversation_id']<1
        ||!in_array($row['notification_status']??null,['none','queued','sending','sent','failed','suppressed','uncertain'],true)
        ||!array_key_exists('channel',$row)||!in_array($row['channel'],[null,'account','email'],true))return null;
    $times=['saved_at_ms','queued_at_ms','sent_at_ms','failed_at_ms','viewed_at_ms','replied_at_ms'];
    foreach($times as $key)if(!array_key_exists($key,$row)||($row[$key]!==null&&(!is_int($row[$key])||$row[$key]<1||$row[$key]>$observed)))return null;
    if($row['saved_at_ms']===null)return null;
    foreach(array_slice($times,1) as $key)if($row[$key]!==null&&$row[$key]<$row['saved_at_ms'])return null;
    if(!array_key_exists('visitor_reply_message_id',$row)||($row['replied_at_ms']===null)!==($row['visitor_reply_message_id']===null)
        ||($row['visitor_reply_message_id']!==null&&(!is_int($row['visitor_reply_message_id'])||$row['visitor_reply_message_id']<=$row['message_id']))
        ||($row['notification_status']==='sent'&&($row['sent_at_ms']===null||$row['channel']===null))
        ||($row['notification_status']==='failed'&&$row['failed_at_ms']===null))return null;
    return array_intersect_key($row,array_flip(['contract','message_id','conversation_id','available','channel','notification_status',...$times,'visitor_reply_message_id']));
}
/** Pure aggregation keeps period event clocks separate from the current evidence backlog. */
function vp3_profile_reply_analytics_rows_v1(array $snapshot,array $window,int $observed): array
{
    if(($snapshot['contract']??null)!=='vp3.profile-reply-evidence.v1'||($snapshot['ready']??null)!==true
        ||!is_array($snapshot['items']??null)||!is_bool($snapshot['truncated']??null))return vp3_profile_reply_analytics_empty_v1();
    $catalog=vp3_profile_reply_analytics_catalog_v1();$counts=$views=$resumed=[];
    foreach(['current','previous'] as $side){$counts[$side]=array_fill_keys(array_keys($catalog),0);$views[$side]=$resumed[$side]=[];}
    $unviewed=$failed=$evidence=$seen=[];$unknown=0;$truncated=$snapshot['truncated']||count($snapshot['items'])>10000;
    foreach(array_slice($snapshot['items'],0,10000) as $candidate){
        $row=vp3_profile_reply_analytics_evidence_v1($candidate,$observed);
        if(!$row||isset($seen[$row['message_id']])){$unknown++;continue;}$seen[$row['message_id']]=true;
        $mid=$row['message_id'];$cid=$row['conversation_id'];
        foreach(['saved_at_ms'=>'reply_messages_saved','queued_at_ms'=>'reply_notifications_queued','sent_at_ms'=>'reply_notifications_sent','failed_at_ms'=>'reply_notifications_failed','viewed_at_ms'=>'reply_messages_viewed'] as $field=>$key){
            $side=vp3_profile_analytics_window_key_v1($row[$field],$window);if($side===null)continue;
            $counts[$side][$key]++;$evidence[]=['reply_event',$cid,$mid,$field,$row[$field]];
        }
        $savedSide=vp3_profile_analytics_window_key_v1($row['saved_at_ms'],$window);
        if($savedSide!==null){$cutoff=$savedSide==='current'?$window['to_utc_ms']:$window['previous']['to_utc_ms'];
            if($row['viewed_at_ms']===null||$row['viewed_at_ms']>=$cutoff)$counts[$savedSide]['reply_messages_unviewed_at_period_end']++;
        }
        $viewSide=vp3_profile_analytics_window_key_v1($row['viewed_at_ms'],$window);
        if($viewSide!==null)$views[$viewSide][]=($row['viewed_at_ms']-$row['saved_at_ms'])/1000;
        $replySide=vp3_profile_analytics_window_key_v1($row['replied_at_ms'],$window);
        if($replySide!==null){
            $previous=$resumed[$replySide][$cid]??null;
            if(!$previous||[$row['replied_at_ms'],$mid]>[$previous['replied_at_ms'],$previous['message_id']])$resumed[$replySide][$cid]=$row;
            $evidence[]=['reply_visitor_return',$cid,$mid,$row['visitor_reply_message_id'],$row['replied_at_ms']];
        }
        if($row['viewed_at_ms']===null)$unviewed[]=$row;
        if($row['notification_status']==='failed')$failed[]=$row;
    }
    $partial=$truncated||$unknown>0;$coverage=$partial?'partial':'complete';$reason=$partial?'source_proof_incomplete':'complete';
    $activity=['contract'=>VP3_PROFILE_REPLY_ANALYTICS_V1,'coverage'=>$coverage,'reason'=>$reason,
        'record_scope'=>'recorded_owner_reply_evidence','clock'=>'server_receipt_utc','metrics'=>[]];
    foreach(['current','previous'] as $side){
        $counts[$side]['median_reply_view_seconds']=vp3_profile_analytics_median_v1($views[$side]);
        $counts[$side]['resumed_conversations']=count($resumed[$side]);$rows=array_values($resumed[$side]);
        usort($rows,static fn(array $a,array $b):int=>[$b['replied_at_ms'],$b['message_id']]<=>[$a['replied_at_ms'],$a['message_id']]);
        // A historical link carries only the committed visitor-reply event.
        // Later notification/viewing changes belong to the current backlog.
        $links=array_map(static fn(array $row):array=>array_intersect_key($row,array_flip(['message_id','conversation_id','visitor_reply_message_id','replied_at_ms'])),array_slice($rows,0,10));
        $activity[$side]=['coverage'=>$coverage,'reason'=>$reason,'view_sample_size'=>count($views[$side]),'resumed'=>$links,'resumed_truncated'=>count($rows)>10];
    }
    foreach($catalog as $key=>[$unit,$label,$definition]){
        $points=[];foreach(['current','previous'] as $side){$value=$counts[$side][$key];$points[$side]=vp3_profile_analytics_point_v1($value,$coverage,$partial?$reason:($value===null?'no_observations':'complete'));}
        $activity['metrics'][]=vp3_profile_analytics_metric_v1($key,'reply_delivery',$label,$unit,$definition,$points['current'],$points['previous']);
    }
    usort($unviewed,static fn(array $a,array $b):int=>[$a['saved_at_ms'],$a['message_id']]<=>[$b['saved_at_ms'],$b['message_id']]);
    usort($failed,static fn(array $a,array $b):int=>[$b['failed_at_ms'],$b['message_id']]<=>[$a['failed_at_ms'],$a['message_id']]);
    $backlog=['contract'=>VP3_PROFILE_REPLY_ANALYTICS_V1,'coverage'=>$coverage,'reason'=>$reason,
        'unviewed_count'=>$partial?null:count($unviewed),'observed_unviewed_count'=>$partial?count($unviewed):null,
        'failed_count'=>$partial?null:count($failed),'observed_failed_count'=>$partial?count($failed):null,
        'unknown_count'=>$unknown,'source_truncated'=>$truncated,'oldest_unviewed'=>array_slice($unviewed,0,10),'failed'=>array_slice($failed,0,10),
        'unviewed_truncated'=>count($unviewed)>10,'failed_truncated'=>count($failed)>10];
    return ['activity'=>$activity,'backlog'=>$backlog,'evidence'=>$evidence];
}
function vp3_profile_reply_analytics_v1(PDO $pdo,int $owner,array $window,int $observed): array
{
    return vp3_profile_reply_analytics_rows_v1(vp3_profile_visitor_replies_owner_rows_v1($pdo,$owner,10001),$window,$observed);
}
