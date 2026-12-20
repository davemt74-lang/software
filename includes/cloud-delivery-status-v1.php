<?php
declare(strict_types=1);

require_once __DIR__.'/agent-worker-health-v1.php';
require_once __DIR__.'/main-feed-v1.php';

/** Durations from server receipts only. Never infer display from acceptance, or
 * expose text, device IDs, addresses, subscriber tokens or push proofs. */
function vp3_delivery_timing_v1(int $now,int $created,int $attempt,int $accepted,int $observed):array
{
    if($created<1 || $created>$now)return [];
    $timing=['created_at'=>gmdate(DATE_ATOM,$created)];
    foreach(['attempt'=>$attempt,'accepted'=>$accepted,'displayed'=>$observed] as $key=>$at){
        if($at>=$created&&$at<=$now)$timing[$key.'_seconds']=$at-$created;
    }
    return $timing;
}

function vp3_delivery_status_v1(PDO $pdo,array $scope,int $now):array
{
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)return [];
    $owner=(int)($scope['owner_user_id']??0);
    $cid=(int)($scope['conversation_id']??0);
    if(!$owner||!$cid||$owner!==(int)($scope['user']['id']??0))return [];
    $health=['minute_backup'=>vp3_minute_status_v1($now,defined('STONEFELLOW_ROOT')?STONEFELLOW_ROOT.'/private/runtime-v125/workers':null,true),
        'minute'=>vp3_minute_status_v1($now,defined('STONEFELLOW_ROOT')?STONEFELLOW_ROOT.'/private/runtime-v125/workers':null)];
    try{
        if(!schema_metadata_table_exists($pdo,'agent_main_feeds_v1'))return $health;
        $feed=vp3_saved_main_feed_v1($pdo,$owner);
        if(!$feed || $feed['conversation_id']!==$cid || $feed['agent_id']!==(int)($scope['agent_id']??-1))return $health;
        if(schema_metadata_column_exists($pdo,'vp3_main_push_v1','accepted_epoch')){
            $q=$pdo->prepare("SELECT post_epoch,attempt_epoch,accepted_epoch,observed_at,last_result
                FROM vp3_main_push_v1 WHERE owner_user_id=? AND conversation_id=? AND agent_id=?
                ORDER BY attempt_epoch DESC LIMIT 1");
            $q->execute([$owner,$cid,$feed['agent_id']]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)$health['main']=['result'=>'not_subscribed'];
            else{
                $state=in_array($row['last_result'],['subscribed','uncertain','accepted','shown','opened','not_displayed','retry','failed','expired','unavailable'],true)
                    ? $row['last_result']:'unknown';
                $health['main']=['result'=>$state]+vp3_delivery_timing_v1($now,(int)$row['post_epoch'],(int)$row['attempt_epoch'],
                    (int)$row['accepted_epoch'],(int)$row['observed_at']);
            }
        }else $health['main']=['result'=>'upgrade_required'];
        if(schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')){
            // Count elapsed opportunities even without a receipt. Never include test
            // pings or a provider refusal that is still scheduled for retry.
            $q=$pdo->prepare("SELECT COUNT(*) AS total,
                SUM(CASE WHEN r.outcome='shown' AND r.observed_epoch BETWEEN r.post_epoch AND r.post_epoch+5 THEN 1 ELSE 0 END) AS prompt,
                SUM(CASE WHEN r.outcome='not_displayed' THEN 1 ELSE 0 END) AS rejected,
                SUM(CASE WHEN r.observed_epoch=0 THEN 1 ELSE 0 END) AS unconfirmed
                FROM vp3_main_receipts_v2 r JOIN vp3_main_push_v1 s ON s.installation=r.installation
                WHERE s.owner_user_id=? AND s.conversation_id=? AND s.agent_id=? AND r.attempt_epoch>=?
                AND r.category<>'test' AND r.outcome<>'retry' AND r.post_epoch<=?");
            $q->execute([$owner,$cid,$feed['agent_id'],$now-86400,$now-5]);
            $health['main_day']=array_map('intval',$q->fetch(PDO::FETCH_ASSOC));
        }
        if(schema_metadata_table_exists($pdo,'vp3_phone_push_outbox_v1')){
            $q=$pdo->prepare("SELECT o.created_epoch,o.send_started_epoch,o.provider_accepted_epoch,o.client_observed_epoch,o.state
                FROM vp3_phone_push_outbox_v1 o JOIN vp3_phone_devices_v1 d
                    ON d.id=o.device_id AND d.owner_user_id=o.owner_user_id AND d.token_hash=o.credential_hash
                WHERE o.owner_user_id=? AND d.device_status='approved' AND d.expires_at>?
                ORDER BY o.created_epoch DESC,o.updated_epoch DESC LIMIT 1");
            $q->execute([$owner,$now]);
            if($row=$q->fetch(PDO::FETCH_ASSOC)){
                $state=in_array($row['state'],['queued','retry','claimed','sending','accepted','failed','expired','cancelled','uncertain'],true)
                    ? $row['state']:'unknown';
                $health['phone']=['result'=>$state]+vp3_delivery_timing_v1($now,(int)$row['created_epoch'],(int)$row['send_started_epoch'],
                    (int)$row['provider_accepted_epoch'],(int)$row['client_observed_epoch']);
            }
        }
    }catch(Throwable){$health['unavailable']=true;}
    return $health;
}
