<?php
declare(strict_types=1);

/** A buyer response is evidence separate from payment, carrier and warehouse state. */
function vp3_store_confirmation_v1(PDO $pdo,array $row,array $packages):array
{
    $q=$pdo->prepare("SELECT event_type,detail_json,created_at FROM vp3_hardware_store_events_v1
        WHERE order_id=? AND event_type IN ('payment_verified','payment_restored','buyer_received','delivery_issue','delivery_resolved')
        ORDER BY event_sequence");
    $q->execute([$row['id']]);
    $history=[];$verified=null;
    foreach($q as $e){
        $when=gmdate('c',(int)$e['created_at']);
        if(str_starts_with($e['event_type'],'payment_')){$verified=$when;continue;}
        $detail=json_decode($e['detail_json'],true,8,JSON_THROW_ON_ERROR);
        $history[$detail['package']]=['response'=>$detail['response'],'at'=>$when,'note'=>$detail['note']??''];
    }
    return vp3_store_receipt_v1($row,$packages,$verified,$history);
}

function vp3_store_receipt_v1(array $row,array $packages,?string $verified,array $history):array
{
    $result=['verified_at'=>$verified,'shipments'=>[]];
    if(!$verified||!in_array($row['fulfillment_status'],['shipped','completed'],true))return $result;
    // Legacy single shipments must actually have a tracking number.
    if(!$packages&&trim($row['tracking_number'])!=='')$packages[]=['id'=>'single','tracking'=>$row['tracking_number'],
        'delivered_at'=>$row['fulfillment_status']==='completed'?$row['updated_at']:null];
    foreach($packages as $p){
        $id=$p['id'];
        $result['shipments'][]=['package'=>$id,'tracking'=>$p['tracking'],'store_confirmed'=>(bool)$p['delivered_at']]
            +($history[$id]??['response'=>'awaiting','at'=>null,'note'=>'']);
    }
    return $result;
}

function vp3_store_delivery_response_v1(PDO $pdo,array $user,array $input):array
{
    vp3_hardware_store_fields_v1($input,['id','package','response','expected_revision','confirmed','note']);
    $answer=$input['response']??null;
    if(!in_array($answer,['received','missing','damaged','resolved'],true)||($input['confirmed']??null)!==true)
        throw new InvalidArgumentException('Choose and confirm the delivery response.');
    $resolve=$answer==='resolved';
    $note=vp3_hardware_text_v1($input['note']??'',500,$resolve);
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$input,$answer,$resolve,$note){
        $actor=(int)vp3_hardware_store_scope_v1($pdo,$user,$resolve)['id'];
        $id=vp3_hardware_id_v1($input['id']??null);
        $row=vp3_hardware_store_order_row_v1($pdo,$id,true);
        if(!$resolve&&(int)$row['owner_user_id']!==$actor)throw new RuntimeException('Order unavailable.',404);
        if($row['kind']!=='purchase'||vp3_store_test_order_v1($pdo,$row)||!$row['paid_at']||!$row['stripe_payment_id']
            ||($input['expected_revision']??null)!==(int)$row['revision'])
            throw new RuntimeException('Refresh the verified order and review its delivery status.',409);
        $receipt=vp3_store_confirmation_v1($pdo,$row,vp3_store_packages_v6($pdo,$id,true));
        $package=$input['package']??null;$item=null;
        foreach($receipt['shipments'] as $s)if($s['package']===$package)$item=$s;
        if(!$item)throw new RuntimeException('Choose a shipment on this order.',409);
        $state=$item['response'];
        $open=in_array($state,['missing','damaged'],true);
        if($resolve!==$open||$answer===$state||($state==='received'&&$answer!=='damaged'))
            throw new RuntimeException('This response is already recorded or needs store review.',409);
        $type=$resolve?'delivery_resolved':($answer==='received'?'buyer_received':'delivery_issue');
        vp3_hardware_store_event_v1($pdo,$id,$actor,$type,['package'=>$package,'tracking_number'=>$item['tracking'],'response'=>$answer,'note'=>$note]);
        $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET revision=revision+1,updated_at=? WHERE id=?')->execute([time(),$id]);
        return ['order'=>vp3_hardware_store_order_view_v1($pdo,vp3_hardware_store_order_row_v1($pdo,$id))];
    });
}

/** Return a count and a bounded list of order links, without customer or payment data. */
function vp3_store_open_deliveries_v1(PDO $pdo):array
{
    $sql="SELECT order_id,MAX(event_sequence) AS latest,
        SUM(CASE WHEN event_type='delivery_issue' THEN 1 ELSE -1 END) AS unresolved
        FROM vp3_hardware_store_events_v1 WHERE event_type IN ('delivery_issue','delivery_resolved')
        GROUP BY order_id HAVING SUM(CASE WHEN event_type='delivery_issue' THEN 1 ELSE -1 END)>0";
    return ['count'=>(int)$pdo->query("SELECT SUM(unresolved) FROM ($sql) issues")->fetchColumn(),
        'orders'=>$pdo->query($sql.' ORDER BY latest DESC LIMIT 10')->fetchAll(PDO::FETCH_COLUMN)];
}
