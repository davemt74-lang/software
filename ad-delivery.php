<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/ad-budget-alerts.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { header('Allow: GET'); http_response_code(405); exit; }
try {
    $db=db(); $user=current_user();
    vp3_specialist_runtime_assert_v1($db,$user,'advertising');
    if(vp3_participant_scope_v1()!==null)throw new DomainException('Owner access required.',403);
    if(isset($_GET['render'])&&!isset($_GET['deposit'])){
        $render=$_GET['render'];
        if(!is_string($render)||!preg_match('/^[a-f0-9]{64}$/D',$render))throw new DomainException('Delivery unavailable.',404);
        $delivery=ad_tx($db,fn()=>ad_render_details($db,(int)$user['id'],$render));
        $refresh=url('/ad-delivery.php?render='.$render);
    }else{
        $deposit=$_GET['deposit']??'';
        if(isset($_GET['render'])||!is_string($deposit)||!preg_match('/^[a-f0-9]{32}$/D',$deposit))throw new DomainException('Delivery unavailable.',404);
        $delivery=ad_tx($db,fn()=>ad_recovery_delivery_details($db,$user,$deposit));
        $refresh=url('/ad-delivery.php?deposit='.$deposit);
    }
} catch (Throwable $error) {
    $code=(int)$error->getCode();
    http_response_code(in_array($code,[403,404],true)?$code:500);
    exit('Delivery unavailable.');
}
$money=static fn(int $cents):string=>'$'.number_format($cents/100,2);
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Delivery details · Advertising Specialist</title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"></head>
<body><main class="delivery-details"><?php if(isset($delivery['message'])):?><a href="<?=e(url('/chat.php?'.http_build_query(['agent'=>$delivery['agent']?:'system','conversation_id'=>$delivery['conversation'],'message_id'=>$delivery['message']])))?>">Back to recovery card</a> · <?php endif;?><a href="<?=e(url('/ad-history.php?id='.$delivery['campaign']))?>">View campaign history</a>
<h1>Delivery details</h1><h2><?=e($delivery['product'])?></h2>
<p>Revision <?=(int)$delivery['revision']?> · <?=e(gmdate('M j, Y H:i',$delivery['delivered_at']))?> UTC · <?=$delivery['personalized']?'Personalized':'Brand artwork'?></p>
<?php if($delivery['archived']):?><figure><img src="<?=e(url('/ad-performance.php?'.http_build_query(['id'=>$delivery['campaign'],'image'=>$delivery['revision']])))?>" alt="<?=e($delivery['product'].' published artwork, revision '.$delivery['revision'])?>">
<figcaption>Published brand artwork</figcaption></figure><?php else:?><p>Archived artwork unavailable for this revision.</p><?php endif;?>
<h2>Why it matched</h2><p><?=e($delivery['reason'])?></p>
<?php if($delivery['keywords']):?><p>Matched keywords · <?=e(implode(', ',$delivery['keywords']))?></p><?php endif;?>
<h2>Placement activity</h2>
<dl><?php foreach(['Render charge'=>$money($delivery['charge']),...(isset($delivery['balance'])?['Balance after delivery'=>$money($delivery['balance'])]:[]),
    'Clicks'=>$delivery['clicks'],'Click charges'=>$money($delivery['click_spend']),'Saved to Considering'=>$delivery['saves']?'Yes':'No',
    'Confirmed orders'=>$delivery['orders']] as $label=>$value):?>
<div><dt><?=e($label)?></dt><dd><?=e((string)$value)?></dd></div><?php endforeach;?></dl>
<a href="<?=e($refresh)?>">Refresh activity</a>
</main></body></html>
