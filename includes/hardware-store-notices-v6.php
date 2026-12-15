<?php
declare(strict_types=1);

/** Opaque choices expire with the particular device and its mutual update grant. */
function vp3_store_phones_v6(PDO $pdo,int $owner,bool $lock=false):array
{
    require_once __DIR__.'/schema-metadata.php';
    if(!schema_metadata_table_exists($pdo,'vp3_phone_devices_v1'))return [];
    require_once __DIR__.'/phone-tracking-v1.php';
    if(!vp3_phone_communication_ready_v1($pdo)||!vp3_phone_information_ready_v1($pdo))return [];
    $out=[];
    $rows=vp3_dispatch_rows_v4($pdo,"SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status='approved' AND device_role='owner' AND expires_at>? ORDER BY id LIMIT 50".($lock?vp3_hardware_store_lock_v1($pdo):''),[$owner,time()]);
    foreach($rows as $device){
        $p=vp3_phone_communication_row_v1($pdo,$device,$lock);
        if(!vp3_phone_information_allowed_v1($p))continue;
        $key=hash('sha256',implode('|',['store',$owner,$device['id'],$device['token_hash'],$device['generation'],$p['profile_id'],$p['revision']]));
        $out[$key]=[$device,$p];
    }
    return $out;
}

function vp3_store_prefs_v6(PDO $pdo,int $owner,bool $lock=false):array
{
    return vp3_dispatch_rows_v4($pdo,'SELECT * FROM vp3_store_preferences_v6 WHERE owner_user_id=?'.($lock?vp3_hardware_store_lock_v1($pdo):''),[$owner])[0]
        ??['revision'=>0,'enabled'=>1,'phone_key'=>'','after_seq'=>0];
}

function vp3_store_notifications_v6(PDO $pdo,array $user,array $d,bool $save):array
{
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$d,$save){
        $owner=(int)vp3_hardware_store_scope_v1($pdo,$user)['id'];
        $p=vp3_store_prefs_v6($pdo,$owner,$save);
        $phones=vp3_store_phones_v6($pdo,$owner,$save);
        if($save){
            if(($d['revision']??null)!==(int)$p['revision'])throw new RuntimeException('Refresh notification preferences.',409);
            $enabled=$d['enabled']??null;$key=$d['phone']??'';
            if(!is_bool($enabled)||!is_string($key)||($key!==''&&(!$enabled||!isset($phones[$key]))))throw new InvalidArgumentException('Choose an eligible owner phone.');
            $seq=(int)$pdo->query('SELECT COALESCE(MAX(event_sequence),0) FROM vp3_hardware_store_events_v1')->fetchColumn();
            $query=$p['revision']?'UPDATE vp3_store_preferences_v6 SET enabled=?,phone_key=?,after_seq=?,revision=revision+1 WHERE owner_user_id=?':
                'INSERT INTO vp3_store_preferences_v6(enabled,phone_key,after_seq,owner_user_id,revision) VALUES(?,?,?,?,1)';
            $pdo->prepare($query)->execute([(int)$enabled,$key,$seq,$owner]);
            $p=vp3_store_prefs_v6($pdo,$owner,true);
        }
        $choices=[];
        foreach($phones as $key=>[$device])$choices[]=['key'=>$key,'name'=>$device['device_name']];
        $latest=vp3_dispatch_rows_v4($pdo,"SELECT phone_result FROM vp3_hardware_notices_v6 WHERE owner_user_id=? AND source_kind IN ('offer','order') ORDER BY created_at DESC,source_seq DESC LIMIT 1",[$owner]);
        return ['enabled'=>(bool)$p['enabled'],'phone'=>$p['phone_key'],'phones'=>$choices,'revision'=>(int)$p['revision'],'latest'=>$latest[0]['phone_result']??null];
    });
}

function vp3_store_phone_notice_v6(PDO $pdo,int $owner,array $item):string
{
    if($item['kind']==='bench')return 'Main Feed';
    $pref=vp3_store_prefs_v6($pdo,$owner,true);
    if(!$pref['enabled']||!$pref['phone_key']||$item['sequence']<=(int)$pref['after_seq'])return 'Main Feed';
    $pdo->exec('SAVEPOINT store_phone_v6');
    try{
        $target=vp3_store_phones_v6($pdo,$owner,true)[$pref['phone_key']]??null;
        $result='Review phone access';
        if($target){
            [$device,$profile]=$target;
            vp3_phone_account_v1($pdo,$owner,true);
            $ref=bin2hex(random_bytes(16));
            vp3_phone_information_action_v1($pdo,$device,'information_create',[
                'device_id'=>$device['id'],'generation'=>(int)$device['generation'],'profile_id'=>$profile['profile_id'],
                'profile_revision'=>(int)$profile['revision'],'exchange_id'=>$ref,'kind'=>'update','message'=>$item['text']
            ],time(),false);
            $push=schema_metadata_table_exists($pdo,'vp3_phone_push_outbox_v1')&&vp3_dispatch_rows_v4($pdo,
                "SELECT 1 FROM vp3_phone_push_outbox_v1 WHERE device_id=? AND owner_user_id=? AND source_id=? AND source_type='agent_request' AND state='queued'",[$device['id'],$owner,$ref]);
            $result=$push?'Phone push queued':'Phone update saved without push';
        }
    }catch(RuntimeException $e){
        if($e instanceof PDOException)throw $e;
        $pdo->exec('ROLLBACK TO SAVEPOINT store_phone_v6');
        $result='Phone unavailable';
    }
    $pdo->exec('RELEASE SAVEPOINT store_phone_v6');
    return $result;
}

function vp3_store_attention_v6(PDO $pdo,int $owner,array $seen):?array
{
    $p=vp3_store_prefs_v6($pdo,$owner);
    if(!$p['enabled'])return null;
    $q=$pdo->prepare("SELECT e.event_sequence,e.detail_json,e.event_type,o.id,o.total_cents,o.revision,o.fulfillment_status,o.payment_status
        FROM vp3_hardware_store_events_v1 e JOIN vp3_hardware_store_orders_v1 o ON o.id=e.order_id
        LEFT JOIN vp3_hardware_notices_v6 n ON n.owner_user_id=o.owner_user_id AND n.source_seq=e.event_sequence AND n.source_kind IN ('order','offer')
        WHERE o.owner_user_id=? AND n.source_seq IS NULL AND (
        (o.kind='quote' AND o.fulfillment_status='quoted' AND e.event_type='offer_sent' AND e.event_sequence>?)
        OR (o.kind='purchase' AND e.created_at>=? AND e.event_sequence>? AND e.event_type IN ('payment_verified','payment_review','payment_refunded','payment_restored','credit_accepted','fulfillment_updated','package_delivered','warranty_update','checkout_failed','late_payment_review','dispute_updated','delivery_resolved')))
        ORDER BY CASE WHEN e.event_type='offer_sent' THEN 0 ELSE 1 END,e.event_sequence");
    $q->execute([$owner,(int)($seen['offer']??0),time()-604800,(int)($seen['order']??0)]);
    foreach($q as $r){
        $d=json_decode($r['detail_json'],true,24,JSON_THROW_ON_ERROR);
        $id=$r['id'];$short=substr($id,0,8);$kind='order';
        if($r['event_type']==='offer_sent'){
            if(($d['checkout_kind']??null)==='test')continue;
            if(($d['version']??0)!==(int)$r['revision']||($d['expires_at']??0)<=time())continue;
            $kind='offer';
            $text='Hardware · Quote '.$short.' is ready for review. The offer is $'.number_format($d['total_cents']/100,2).
                ($d['tax_mode']==='stripe_automatic'?' before tax':'').'. Open VP3 Store → My orders to review the items and terms.';
        }else{
            $order=vp3_hardware_store_order_row_v1($pdo,$id);
            if(vp3_store_test_order_v1($pdo,$order))continue;
            $detail=match($r['event_type']){
                'delivery_resolved'=>'The store reviewed your delivery report. Open this order to see the resolution.',
                'payment_verified'=>$r['payment_status']==='paid'?'Payment confirmed · $'.number_format(($d['total_cents']??$r['total_cents'])/100,2):'',
                'payment_review','late_payment_review'=>$r['payment_status']==='review_required'?'Your payment is under review.':'',
                'payment_refunded'=>$r['payment_status']==='refunded'?'Payment refunded.':'',
                'payment_restored'=>$r['payment_status']==='paid'?'Payment verified after review.':'',
                'credit_accepted'=>'Partial refund confirmed · $'.number_format($d['refunded_cents']/100,2),
                'checkout_failed'=>$r['payment_status']==='failed'?'Checkout was unsuccessful.':'',
                'dispute_updated'=>'Payment dispute · '.$d['status'],
                'fulfillment_updated'=>($d['to']??'')!==$r['fulfillment_status']?'':match($d['to']){
                    'shipped'=>'Shipped · tracking '.mb_substr($d['tracking_number'],0,80),
                    'completed'=>'Delivery confirmed.','ready'=>'Packed and ready for shipping.',default=>''},
                'package_delivered'=>'Package '.$d['tracking_number'].' delivered.'.($d['complete']?' All packages delivered.':''),
                'warranty_update'=>'Service · '.$d['outcome'].'.',
                default=>''
            };
            if($detail==='')continue;
            $text='VP3 Store · Order '.$short.' · '.$detail.' Open My orders for details.';
        }
        return ['kind'=>$kind,'id'=>$id,'sequence'=>(int)$r['event_sequence'],'text'=>$text];
    }
    return null;
}
