<?php
declare(strict_types=1);

require_once __DIR__.'/profile-commerce-lifecycle-v1100.php';

/**
 * Apply the request predicate and clock before LIMIT, including for orders outside
 * the recent-order window. Invalid legacy JSON has no authority. All writes still
 * go through the existing seller workflow and its locked order recheck.
 */
function profile_commerce_request_page_v1100(PDO $pdo,int $owner,int $limit,int $offset=0,bool $open=false):array
{
    if($owner<1)return [];
    $limit=max(1,min(200,$limit));$offset=max(0,$offset);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $field=static function(string $path)use($sqlite):string{
        $value="JSON_EXTRACT(CASE WHEN JSON_VALID(metadata_json) THEN metadata_json ELSE '{}' END,'$.$path')";
        return $sqlite?$value:"JSON_UNQUOTE($value)";
    };
    $source=$field('source');$status=$field('customer_refund_request.status');$clock=$field('customer_refund_request.requested_at');
    $statuses=$open?"'pending','seller_refund_submitted'":"'pending','seller_refund_submitted','declined'";
    $q=$pdo->prepare("SELECT * FROM agent_commerce_orders_v800 WHERE owner_user_id=?
        AND $source='profile_commerce_v900' AND $status IN ($statuses)
        ORDER BY $clock DESC,id DESC LIMIT $limit OFFSET $offset");
    $q->execute([$owner]);$out=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $order){
        if(!profile_commerce_order_is_profile_v900($order))continue;
        $request=profile_commerce_customer_refund_request_v1100($order);
        if(!$request||($open&&$request['status']==='declined'))continue;
        $order['refund_request']=$request;$out[]=$order;
    }
    return $out;
}

function profile_commerce_refund_requests_for_owner_v1100(PDO $pdo,int $ownerUserId,int $limit=100): array
{
    $out=profile_commerce_request_page_v1100($pdo,$ownerUserId,$limit);
    foreach($out as $i=>$order)$out[$i]['items']=agent_commerce_order_items_v800($pdo,(int)$order['id']);
    return $out;
}

function profile_commerce_owner_approve_refund_request_v1100(PDO $pdo,int $ownerUserId,int $orderId,array $actor): array
{
    if($ownerUserId<1||$orderId<1)throw new RuntimeException('Profile Commerce order not found.');
    $lockName='vp3-profile-refund-request:'.substr(hash('sha256',$ownerUserId.'|'.$orderId),0,48);$lock=$pdo->prepare('SELECT GET_LOCK(?,10)');$lock->execute([$lockName]);if((int)$lock->fetchColumn()!==1)throw new RuntimeException('This refund request is already being reviewed.');
    try{
        $order=profile_commerce_order_for_owner_v900($pdo,$ownerUserId,$orderId);if(!$order)throw new RuntimeException('Profile Commerce order not found.');
        $request=profile_commerce_customer_refund_request_v1100($order);if(!$request||$request['status']!=='pending')throw new RuntimeException('There is no pending customer refund request.');
        $remaining=max(0,(int)$order['amount_paid_cents']-(int)$order['amount_refunded_cents']);$amount=min($remaining,max(0,(int)$request['requested_amount_cents']));if($amount<1)throw new RuntimeException('This order has no refundable balance.');
        $reason=trim((string)$request['reason']);if($reason==='')$reason='Customer refund request';
        profile_commerce_refund_order_v900($pdo,$ownerUserId,$orderId,$amount,mb_strimwidth('Customer request: '.$reason,0,500,''),$actor,true);
        return profile_commerce_owner_refund_request_set_v1100($pdo,$ownerUserId,$orderId,'seller_refund_submitted');
    }finally{
        try{$release=$pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);}catch(Throwable $ignored){}
    }
}

function profile_commerce_owner_decline_refund_request_v1100(PDO $pdo,int $ownerUserId,int $orderId): array
{
    return profile_commerce_owner_refund_request_set_v1100($pdo,$ownerUserId,$orderId,'declined');
}
