<?php
declare(strict_types=1);

/** The projection used in Activity Center never returns a recipient key, token,
 * message, endpoint, exception, payload or provider response body. */
function vp3_alert_projection_v4(array $r):array
{
    $out=[];
    foreach(['kind','stage','reason'] as $field){
        if(preg_match('/^[a-z][a-z0-9_]{0,63}$/D',(string)($r[$field]??'')))$out[$field]=$r[$field];
    }
    foreach(['created','attempt','accepted','shown','opened','retry','failed'] as $field)
        if((int)($r[$field]??0)>0)$out[$field]=(int)$r[$field];
    if(!empty($r['event_ref']))$out['trace']=substr(hash('sha256','alert:'.$r['event_ref']),0,10);
    return $out;
}

function vp3_alert_history_v4(PDO $db,int $owner,string $channel,string $id,int $now,int $next=0):array
{
    $events=[];$test=null;$since=$now-86400;
    $journal=schema_metadata_table_exists($db,'vp3_alert_targets_v4');
    if($id!==''&&$channel==='main'&&schema_metadata_column_exists($db,'vp3_main_receipts_v2','opened_epoch')){
        $code=schema_metadata_column_exists($db,'vp3_main_receipts_v2','delivery_code')?'delivery_code':'NULL';
        $sql="SELECT event_ref,category AS kind,outcome AS stage,post_epoch AS created,
            attempt_epoch AS attempt,accepted_epoch AS accepted,opened_epoch AS opened,$code AS reason,
            CASE WHEN outcome='not_displayed' THEN observed_epoch ELSE 0 END AS failed,
            CASE WHEN outcome IN ('shown','opened') THEN observed_epoch ELSE 0 END AS shown
            FROM vp3_main_receipts_v2 WHERE installation=? AND attempt_epoch>=? AND category {OP} 'test'
            ORDER BY attempt_epoch DESC,event_ref DESC LIMIT 8";
    }
    if($id!==''&&$channel==='phone'&&schema_metadata_table_exists($db,'vp3_phone_push_outbox_v1')){
        $items=schema_metadata_table_exists($db,'vp3_phone_agent_items_v1');
        $notices=schema_metadata_table_exists($db,'vp3_phone_owner_notices_v1');
        $preview=schema_metadata_column_exists($db,'vp3_phone_push_outbox_v1','preview_result')?'o.preview_result':'NULL';
        $kind=($items?'i.source_kind,':'').($notices?'n.kind,':'').'o.source_type';
        $join=$items?" LEFT JOIN vp3_phone_agent_items_v1 i ON o.source_type='agent_item' AND i.owner_user_id=o.owner_user_id AND i.item_ref=o.source_id":'';
        if($notices)$join.=" LEFT JOIN vp3_phone_owner_notices_v1 n ON o.source_type='owner_notice' AND n.owner_user_id=o.owner_user_id AND n.notice_ref=o.source_id";
        if($items||$notices)$kind="COALESCE($kind)";
        $sql="SELECT o.event_ref,$kind AS kind,o.state AS stage,o.created_epoch AS created,
            o.send_started_epoch AS attempt,o.provider_accepted_epoch AS accepted,o.client_observed_epoch AS shown,
            o.opened_epoch AS opened,o.last_code AS reason,$preview AS preview,
            CASE WHEN o.state='retry' THEN o.available_epoch ELSE 0 END AS retry
            FROM vp3_phone_push_outbox_v1 o $join WHERE o.owner_user_id=? AND o.device_id=?
            AND o.created_epoch>=? AND o.source_type {OP} 'test' ORDER BY o.created_epoch DESC,o.event_ref DESC LIMIT 8";
    }
    if(isset($sql)){
        foreach(['<>','='] as $op){
            $q=$db->prepare(str_replace('{OP}',$op,$sql));
            $q->execute($channel==='main'?[$id,$since]:[$owner,$id,$since]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
                if($r['opened'])$r['stage']='opened';
                elseif($r['shown'])$r['stage']='shown';
                elseif(in_array($r['stage'],['accepted','uncertain'],true)&&in_array($r['preview']??null,['display_failed','preview_failed'],true)){
                    $r['stage']='not_displayed';$r['reason']=$r['preview'];
                }
                if($channel==='main'&&$r['stage']==='retry'&&$next>$now)$r['retry']=$next;
                if($op==='='){$test=vp3_alert_projection_v4($r);break;}
                $events[]=vp3_alert_projection_v4($r);
            }
        }
    }
    if($id!==''&&$channel==='main'&&schema_metadata_table_exists($db,'vp3_main_pending_v2')){
        $q=$db->prepare("SELECT kind,created_epoch AS created,'queued' AS stage FROM vp3_main_pending_v2
            WHERE installation=? ORDER BY created_epoch DESC LIMIT 5");
        $q->execute([$id]);
        foreach($q as $r)$events[]=vp3_alert_projection_v4($r);
    }
    if($journal){
        $q=$db->prepare("SELECT kind,reason,created_epoch AS created,checked_epoch AS attempt,next_epoch AS retry,
            CASE WHEN next_epoch>0 THEN 'queued' ELSE 'skipped' END AS stage FROM vp3_alert_targets_v4
            WHERE owner_user_id=? AND channel=? AND destination=? AND created_epoch>=?
            AND reason NOT IN ('outbox','canvas_inbox') ORDER BY created_epoch DESC LIMIT 6");
        $q->execute([$owner,$channel,$id,$since]);
        foreach($q as $r)$events[]=vp3_alert_projection_v4($r);
    }
    usort($events,static fn($a,$b)=>($b['attempt']??$b['created']??0)<=>($a['attempt']??$a['created']??0));
    return ['activity'=>array_slice($events,0,6),'test'=>$test];
}
