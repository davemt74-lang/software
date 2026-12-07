<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_once __DIR__.'/includes/agent-specialist-runtime-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit;}
$user=current_user();$owner=(int)$user['id'];$db=db();$id=(string)($_GET['t']??'');
if(!table_exists('vp3_ad_tests'))redirect(url('/upgrade.php'));
$r=ad_row($db,'SELECT * FROM vp3_ad_tests WHERE id=? AND owner=?',[$id,$owner]);
if(!$r){http_response_code(404);exit('Private test unavailable.');}
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!verify_csrf()){http_response_code(403);exit;}
    try{
        vp3_specialist_runtime_assert_v1($db,$user,'advertising');
        ad_test_campaign($db,$owner,'ad-'.$r['campaign'].'-'.$r['revision']);
        if(($_POST['action']??'')==='save'){ad_test_consider($db,$owner,$id);redirect(url('/ad-campaign-test.php?t='.$id));}
        if(($_POST['action']??'')==='checkout')redirect(ad_test_checkout($db,$owner,$id));
        throw new DomainException('Unknown action.');
    }catch(Throwable $e){http_response_code(409);$error=$e instanceof DomainException?$e->getMessage():'Test action unavailable.';}
}
$s=json_decode($r['snapshot'],true);$date=static fn($v)=>gmdate('Y-m-d H:i:s',(int)$v).' UTC';
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Private purchase trace</title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"><main class="affiliate-trace">
<a href="<?=e(url('/advertising.php?id='.$r['campaign']))?>">Advertising Specialist</a><h1>Private purchase trace</h1><h2><?=e($s['brand'].' · '.$s['product'])?></h2>
<p><?=e($s['description'])?> · <?=e(implode(', ',$s['keywords']))?></p><p><?=e($s['reason'])?></p>
<p>Campaign destination <code><?=e($s['destination'])?></code></p><p>Test click ID <code><?=e($id)?></code></p>
<ol><?php foreach(['created_at'=>'Match tested','considered'=>'Saved to Considering','clicked'=>'Opened test checkout','paid'=>'Added to Inbox','refunded'=>((int)$r['returned']===(int)$r['gross']?'Full refund':'Partial refund')] as $key=>$label):if($r[$key]):?><li><?=e($label)?> · <?=e($date($r[$key]))?></li><?php endif;endforeach;?></ol>
<?php if($r['paid']):?><p>Test order <?=e($r['order_ref'])?> · Merchandise $<?=number_format($r['gross']/100,2)?> · Refunded $<?=number_format($r['returned']/100,2)?></p><?php endif;?>
<p>Ad spend $0.00 · Affiliate commission $0.00 · Artist earnings $0.00</p>
<?php if($error):?><p role="alert"><?=e($error)?></p><?php endif;?>
<?php if($s['won']):?><form method="post" id="considering"><?=csrf_field()?><?php if(!$r['considered']):?><button name="action" value="save">Save test to Considering</button><?php else:?>
<?php if(ad_row($db,"SELECT id FROM vp3_aff_stores WHERE brand=? AND id=? AND platform='woocommerce' AND active=1",[$owner,$r['store']])):?><p>Use a staging WooCommerce connection with VP3 Affiliate 1.2 or later. Sign in as a store manager.</p><button name="action" value="checkout"><?=!$r['paid']?'Open private WooCommerce checkout':'Open test order in WooCommerce'?></button><?php endif;endif;?></form><?php endif;?>
<a href="<?=e(url('/ad-campaign-test.php?t='.$id))?>">Refresh trace</a></main></html>
