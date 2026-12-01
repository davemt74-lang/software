<?php
declare(strict_types=1);
require_once __DIR__.'/phone-test-mode-native-v1.php';
require_once __DIR__.'/phone-push-events-v1.php';

/** Notification permission is independent from permission to receive an Inbox item. */
function vp3_phone_test_image_notification_v1(PDO $pdo,array $row,array $device,array $item,int $now): array
{
    $c=json_decode($row['config_json'],true,32,JSON_THROW_ON_ERROR);
    $e=vp3_phone_agent_workspace_enrollment_v1($pdo,(int)$row['owner_user_id'],$device['id']);
    if(!$e||!(int)$e['notifications_enabled'])return ['image_notification'=>'off',
        'image_notification_reason'=>'On the companion Agent tab, enable “Notify this phone about new Agent items.”'];
    if(!vp3_phone_push_delivery_ready_v1($pdo))return ['image_notification'=>'unavailable','image_notification_reason'=>'Run Database Upgrade for phone notifications.'];
    try{
        $event=vp3_phone_push_event_enqueue_v1($pdo,$device,['type'=>'agent_item','id'=>$item['item_ref'],'revision'=>(int)$item['revision'],
            'grant_id'=>$c['recipient']['grant_id'],'expires_epoch'=>min($now+3600,(int)$device['expires_at'])],$now);
        if(isset($event['event_ref']))return ['image_notification'=>'queued','image_notification_event_ref'=>$event['event_ref']];
        if(($event['code']??null)==='queue_capacity')return ['image_notification'=>'skipped','image_notification_reason'=>'The phone notification queue is full.'];
        $q=$pdo->prepare('SELECT event_ref FROM vp3_phone_agent_alerts_v1 WHERE owner_user_id=? AND device_id=? AND grant_id=? AND item_ref=?');
        $q->execute([(int)$row['owner_user_id'],$device['id'],$c['recipient']['grant_id'],$item['item_ref']]);$ref=$q->fetchColumn();
        if(is_string($ref))return ['image_notification'=>'queued','image_notification_event_ref'=>$ref];
        return ['image_notification'=>'unavailable','image_notification_reason'=>'Check the companion notification subscription and server push configuration.'];
    }catch(Throwable){return ['image_notification'=>'unavailable','image_notification_reason'=>'The image is in Inbox, but its notification could not be queued.'];}
}
/** Project only source-bound delivery facts. Provider acceptance does not prove display. */
function vp3_phone_test_notification_view_v1(PDO $pdo,array $row,array $result): array
{
    if(!vp3_phone_push_delivery_ready_v1($pdo))return $result;
    $c=json_decode($row['config_json'],true,32,JSON_THROW_ON_ERROR);$g=$c['recipient']??null;if(!is_array($g))return $result;
    foreach(['request'=>'agent_request','image'=>'agent_item'] as $step=>$type){
        $source=$step==='request'?$row['test_id']:($result['item_ref']??null);if(!is_string($source))continue;
        $q=$pdo->prepare('SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_type=? AND source_id=? ORDER BY created_epoch DESC LIMIT 1');
        $q->execute([(int)$row['owner_user_id'],$g['device_id'],$type,$source]);$event=$q->fetch(PDO::FETCH_ASSOC);if(!$event)continue;
        if(!hash_equals($event['credential_hash'],$g['token_hash'])||($step==='image'&&($event['source_grant_id']??null)!==$g['grant_id']))continue;
        $state=$event['state'];
        if((int)$event['opened_epoch']>0)$state='opened';
        elseif((int)$event['client_observed_epoch']>0)$state='displayed';
        elseif((int)$event['provider_accepted_epoch']>0)$state='provider_accepted';
        $result[$step.'_notification']=$state;
        if($event['last_code']!=='')$result[$step.'_notification_code']=$event['last_code'];
    }return $result;
}
/** TEST MODE drains only the exact request/image events that belong to its live grant. */
function vp3_phone_test_notifications_tick_v1(PDO $pdo,int $now,?callable $sender=null,?string $testKey=null): void
{
    if(PHP_SAPI!=='cli')throw new LogicException('Test notification dispatch requires the server worker.');
    if(!vp3_phone_push_delivery_ready_v1($pdo))return;
    require_once __DIR__.'/phone-push-worker-v1.php';
    $transport=$sender===null?vp3_phone_push_transport_ready_v1():['available'=>true,'code'=>'ready'];
    $q=$pdo->prepare("SELECT * FROM vp3_phone_test_runs_v1 WHERE state IN ('running','finished') AND expires_epoch>? ORDER BY created_epoch DESC LIMIT 20");$q->execute([$now]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        try{$live=vp3_phone_test_current_v1($pdo,$row,$now);}catch(RuntimeException){continue;}
        $c=$live['config'];$g=$c['recipient']??null;if(!is_array($g))continue;$r=json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR);
        if(!$transport['available']){vp3_phone_test_patch_v1($pdo,(int)$row['owner_user_id'],$row['test_id'],['notification_worker_code'=>$transport['code']]);continue;}
        foreach(['request'=>'agent_request','image'=>'agent_item'] as $step=>$type){
            if(empty($c[$step]))continue;$id=$step==='request'?$row['test_id']:($r['item_ref']??null);if(!is_string($id))continue;
            $e=$pdo->prepare('SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_type=? AND source_id=? ORDER BY created_epoch DESC LIMIT 1');
            $e->execute([(int)$row['owner_user_id'],$g['device_id'],$type,$id]);$event=$e->fetch(PDO::FETCH_ASSOC);
            if(!$event||!hash_equals($event['credential_hash'],$g['token_hash'])||($step==='image'&&($event['source_grant_id']??null)!==$g['grant_id']))continue;
            $send=$sender??static fn(array $subscription,array $vapid,string $payload,array $options):array=>vp3_phone_push_worker_send_v1($pdo,$subscription,$vapid,$payload,$options);
            vp3_phone_push_delivery_run_v1($pdo,1,'vp3_phone_push_source_current_v1',$send,$now,$testKey,null,$event['event_ref']);
        }
    }
}
