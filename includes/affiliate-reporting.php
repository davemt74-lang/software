<?php
declare(strict_types=1);
require_once __DIR__.'/advertising-campaigns-v1.php';

/** Shopify sends cumulative order snapshots. Only completed money movements count. */
function aff_shopify_order(array $order): ?array
{
    $state=$order['financial_status']??'';
    if(!empty($order['test'])||!in_array($state,['paid','partially_refunded','refunded'],true))return null;
    $click='';
    foreach($order['note_attributes']??[] as $attribute)if(($attribute['name']??'')==='vp3_click')$click=(string)$attribute['value'];
    if($click==='')return null;
    $lines=[];
    foreach($order['line_items']??[] as $item){
        if(empty($item['product_id']))continue; // Custom non-catalog lines cannot be the advertised product.
        $quantity=filter_var($item['quantity']??null,FILTER_VALIDATE_INT);
        if(!$quantity||$quantity<1)throw new InvalidArgumentException('Invalid line quantity.');
        $amount=aff_decimal($item['price']??null)*$quantity;
        foreach($item['discount_allocations']??[] as $discount)$amount-=aff_decimal($discount['amount']??null);
        $lines[aff_id($item['id'])]=['product'=>aff_id($item['product_id']),'eligible'=>aff_minor($amount),'refunded'=>0];
    }
    foreach($order['refunds']??[] as $refund){
        $settled=0;
        foreach($refund['transactions']??[] as $tx){
            if(($tx['kind']??'')==='refund'&&($tx['status']??'')==='success'&&($tx['currency']??'')===$order['currency'])$settled+=aff_decimal($tx['amount']);
        }
        if(!$settled)continue;
        $allocation=[];
        foreach($refund['refund_line_items']??[] as $r){
            $key=aff_id($r['line_item_id']);$allocation[$key]=($allocation[$key]??0)+aff_decimal($r['subtotal']);
        }
        if(array_sum($allocation)>$settled)throw new DomainException('Refund item amounts exceed the completed refund.');
        if(!$allocation && $state!=='refunded')throw new DomainException('Itemize the partial merchandise refund for reconciliation.');
        foreach($allocation as $key=>$amount)if(isset($lines[$key]))$lines[$key]['refunded']+=$amount;
    }
    if($state==='refunded')foreach($lines as &$line)$line['refunded']=$line['eligible'];
    return ['click'=>$click,'order'=>aff_id($order['id']),'currency'=>$order['currency'],'lines'=>array_values($lines)];
}

function aff_receive(PDO $db,array $connection,array $headers,string $raw,string $secret): ?string
{
    if(!$connection['active']||$secret==='')throw new UnexpectedValueException('Disconnected store.');
    if(in_array($connection['platform'],['shopify','shopify_app'],true)){
        $signature=base64_encode(hash_hmac('sha256',$raw,$secret,true));
        if(!hash_equals($signature,$headers['shopify_hmac'])||$headers['shop']!==$connection['shop'])throw new UnexpectedValueException('Invalid Shopify signature.');
        $body=json_decode($raw,true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
        if($headers['topic']==='app/uninstalled'){
            if(($body['myshopify_domain']??'')!==$connection['shop']||isset($body['financial_status']))throw new UnexpectedValueException('Invalid uninstall payload.');
            ad_query($db,"UPDATE vp3_aff_stores SET active=0,secret='' WHERE id=?",[$connection['id']]);return null;
        }
        if(!in_array($headers['topic'],['orders/paid','orders/updated'],true))throw new InvalidArgumentException('Unsupported topic.');
        $report=aff_shopify_order($body);
        if(!$report)return null;
    }else{
        $time=$headers['timestamp'];
        if(!preg_match('/^[0-9]{10}$/D',$time)||abs(time()-(int)$time)>300||
            !hash_equals(hash_hmac('sha256',$connection['id'].'.'.$time.'.'.$raw,$secret),$headers['signature']))throw new UnexpectedValueException('Invalid report signature.');
        $report=json_decode($raw,true,32,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
        if(($report['type']??'')==='campaign_test'){
            ad_test_report($db,$connection,$report);
            return null;
        }
        if(($report['type']??'')==='connection_test')return aff_probe($db,$connection,$report,(int)$time);
        if(($report['status']??'')!=='paid')throw new InvalidArgumentException('A confirmed paid-order snapshot is required.');
    }
    if(!is_array($report['lines']??null)||count($report['lines'])>1000)throw new InvalidArgumentException('Invalid merchandise lines.');
    $order=aff_id($report['order']??null);
    $click=$report['click']??'';
    if(!is_string($click)||!preg_match('/^[a-f0-9]{32}$/D',$click)){
        aff_issue($db,$connection['id'],$order,'missing_click');
        return 'missing_click';
    }
    try{
        aff_report($db,$connection['id'],$click,$order,(string)($report['currency']??''),$report['lines']);
    }catch(AffiliateUnmatchedClick){
        aff_issue($db,$connection['id'],$order,'unmatched_click');
        return 'unmatched_click';
    }
    return null;
}
