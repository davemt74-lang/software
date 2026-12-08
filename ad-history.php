<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/ad-budget-alerts.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if($_SERVER['REQUEST_METHOD']!=='GET'){header('Allow: GET');http_response_code(405);exit;}
try{
    $db=db();$user=current_user();
    vp3_specialist_runtime_assert_v1($db,$user,'advertising');
    if(vp3_participant_scope_v1()!==null)throw new DomainException('Owner access required.',403);
    $id=$_GET['id']??'';$before=$_GET['before']??'';
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)
        ||!is_string($before)||($before!==''&&!preg_match('/^[a-f0-9]{64}$/D',$before)))throw new DomainException('History unavailable.',404);
    $history=ad_tx($db,fn()=>ad_campaign_deliveries($db,(int)$user['id'],$id,$before));
}catch(Throwable $error){
    $code=(int)$error->getCode();http_response_code(in_array($code,[403,404],true)?$code:500);exit('Delivery history unavailable.');
}
$address=url('/ad-history.php?id='.$id);
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Delivery history · Advertising Specialist</title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"></head>
<body><main class="delivery-history"><a href="<?=e(url('/advertising.php?id='.$id))?>">Back to campaign</a>
<h1>Delivery history</h1><h2><?=e($history['product'])?></h2>
<?php if(!$history['rows']):?><p>No ads delivered yet.</p><?php else:?><ol class="delivery-list">
<?php foreach($history['rows'] as $row):?><li>
<strong>Revision <?=(int)$row['revision']?></strong> · <time datetime="<?=gmdate('c',(int)$row['created_at'])?>"><?=gmdate('M j, Y H:i:s',(int)$row['created_at'])?> UTC</time>
<dl><?php foreach(['Render charge'=>'$'.number_format((int)$row['gross']/100,2),'Clicks'=>(int)$row['clicks'],'Saved to Considering'=>$row['considered_at']!==null?'Yes':'No','Confirmed orders'=>(int)$row['orders']] as $label=>$value):?>
<div><dt><?=e($label)?></dt><dd><?=e((string)$value)?></dd></div><?php endforeach;?></dl>
<a href="<?=e(url('/ad-delivery.php?render='.$row['id']))?>">View delivery details</a></li><?php endforeach;?></ol><?php endif;?>
<?php if($before!==''):?><a href="<?=e($address)?>">Latest deliveries</a><?php endif;?>
<?php if($history['next']!==null):?><a href="<?=e($address.'&before='.$history['next'])?>">Older deliveries</a><?php endif;?>
</main></body></html>
