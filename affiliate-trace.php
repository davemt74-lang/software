<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('account.access');
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit;}
$db=db();$brand=(int)current_user()['id'];
if(!table_exists('vp3_aff_probes'))redirect(url('/upgrade.php'));
$id=(string)($_GET['store']??'');
$store=$id==='native'?['id'=>'native','host'=>'VP3 Shop','platform'=>'native','active'=>1]:
    ad_row($db,'SELECT id,host,platform,active FROM vp3_aff_stores WHERE id=? AND brand=?',[$id,$brand]);
if(!$store){http_response_code(404);exit('Store unavailable.');}
$testing=isset($_GET['test'])&&in_array($store['platform'],['woocommerce','direct'],true);
$probe=$testing?ad_row($db,'SELECT * FROM vp3_aff_probes WHERE store=?',[$id]):[];
$q=substr(trim((string)($_GET['q']??'')),0,100);
if($q!==''&&table_exists('vp3_ad_tests')){
    $trial=ad_row($db,"SELECT id FROM vp3_ad_tests WHERE owner=? AND store=? AND (id=? OR (order_ref<>'' AND order_ref=?)) ORDER BY created_at DESC LIMIT 1",[$brand,$id,$q,$q]);
}else $trial=[];
$matches=$q!==''?aff_trace_matches($db,$brand,$id,$q):[];
$trace=count($matches)===1?aff_trace($db,$brand,$id,$matches[0]['placement']):[];
$args=[$id];$filter='';
if($q!==''){$filter=' AND (order_ref=? OR placement=?)';$args[]=$q;$args[]=$q;}
$issues=$id==='native'?[]:ad_query($db,'SELECT * FROM vp3_aff_issues WHERE store=?'.$filter.' ORDER BY received DESC LIMIT 30',$args)->fetchAll();
$recent=($q===''&&!$testing)?ad_query($db,'SELECT c.placement,f.product_name,p.created_at FROM vp3_aff_clicks c JOIN vp3_ad_placements p ON p.id=c.placement LEFT JOIN vp3_ad_offers f ON f.placement=p.id WHERE c.store=? AND p.brand=? ORDER BY p.created_at DESC,p.id LIMIT 30',[$id,$brand])->fetchAll():[];
$link=static fn(string $query)=>url('/affiliate-trace.php?'.http_build_query(['store'=>$id,'q'=>$query]));
$date=static fn($ts)=>gmdate('Y-m-d H:i:s',(int)$ts).' UTC';
$reasons=['missing_click'=>'Missing or invalid click ID. Check that checkout saved the vp3_click value from the product link.',
    'unmatched_click'=>'No matching click for this store. Check the store connection and follow the original campaign link.',
    'unmatched_product'=>'No eligible matching product. Compare the campaign product ID with the purchased line items and their merchandise amounts.'];
$title=$testing?'Test store connection':'Purchase trace';
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?></title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"><main class="affiliate-trace">
<a href="<?=e(url('/affiliate-stores.php'))?>">Affiliate stores</a><h1><?=e($title)?></h1><p><?=e($store['host'])?></p>
<?php if($testing):?>
<?php if(!$store['active']):?><p>Store disconnected. Reconnect it to test reporting.</p>
<?php else:?>
<?php if($store['platform']==='woocommerce'):?><p>In WordPress, open WooCommerce → VP3 Affiliate and select <strong>Send test report</strong>. Then refresh the result here.</p>
<?php else:?><p>Send a signed connection test from the storefront using the <a href="<?=e(url('/integrations/affiliate-reporting.txt'))?>">reporting contract</a>.</p><?php endif;?>
<p role="status"><?=$probe?'Last signed test received '.e($date($probe['received'])):'Waiting for the first signed test report.'?></p>
<?php if($probe):?><p>Receipt <code><?=e($probe['probe'])?></code></p><?php endif;?>
<a href="<?=e(url('/affiliate-trace.php?store='.$id.'&test=1'))?>">Refresh test result</a>
<?php endif; else:?>
<form method="get"><input type="hidden" name="store" value="<?=e($id)?>"><label>Order number or VP3 click ID<input name="q" maxlength="100" required value="<?=e($q)?>"></label><button>Find purchase</button></form>
<?php if($trial):?><p><a href="<?=e(url('/ad-campaign-test.php?t='.$trial['id']))?>">Open private campaign test trace</a></p><?php endif;?>
<?php if($trace): $p=$trace['placement'];?><h2><?=e($p['product_name']?:'Product')?></h2><p>Store product <?=e($p['item'])?> · Commission rate <?=number_format($p['rate']/100,2)?>%</p>
<p>Click ID <code><?=e($p['id'])?></code></p>
<?php if($trace['steps']):?><ol><?php foreach($trace['steps'] as $step):?><li><?=e($step['label'])?> <small><?=e($date($step['time']))?></small></li><?php endforeach;?></ol><?php endif;?>
<?php if(!$trace['orders']):?><p>Awaiting a matched paid order.</p><?php endif;?>
<?php foreach($trace['orders'] as $o):?><p><strong>Order <?=e($o['order_ref'])?></strong> · Eligible $<?=number_format($o['eligible']/100,2)?> · Refunded $<?=number_format($o['returned']/100,2)?> · Current commission $<?=number_format($o['commission']/100,2)?></p><?php endforeach;?>
<?php elseif($matches):?><h2>Matching placements</h2><?php foreach($matches as $m):?><p><a href="<?=e($link($m['placement']))?>"><?=e($m['placement'])?></a></p><?php endforeach;?>
<?php elseif($q!==''&&!$issues&&!$trial):?><p>No matching order or click for this store.</p><?php endif;?>
<?php if($recent):?><h2>Recent placements</h2><?php foreach($recent as $r):?><p><a href="<?=e($link($r['placement']))?>"><?=e($r['product_name']?:'Product')?> · <?=e($r['placement'])?></a></p><?php endforeach;endif;?>
<?php if($issues):?><h2>Unmatched reports</h2><?php foreach($issues as $issue):?><p>Order <?=e($issue['order_ref'])?> · <?=e($date($issue['received']))?><br><?=e($reasons[$issue['reason']]??'Review the store report.')?>
<?php if($issue['placement']):?><a href="<?=e($link($issue['placement']))?>">View click</a><?php endif;?></p><?php endforeach;endif;?>
<?php endif;?></main></html>
