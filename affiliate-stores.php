<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('account.access');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit;}
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
$db=db();$brand=(int)current_user()['id'];$error='';$issued='';
if(!table_exists('vp3_aff_probes'))redirect(url('/upgrade.php'));
function aff_host(string $value): string {
    $host=strtolower(trim($value));
    if(!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||!str_contains($host,'.')||strlen($host)>190)throw new InvalidArgumentException('Enter a storefront hostname without a path.');
    return $host;
}
if(isset($_GET['package'])){
    $store=ad_row($db,'SELECT id,platform,client FROM vp3_aff_stores WHERE id=? AND brand=? AND active=1',[(string)$_GET['package'],$brand]);
    if(!$store||!in_array($store['platform'],['shopify','woocommerce'],true)){http_response_code(404);exit;}
    require_once __DIR__.'/includes/affiliate-packages.php';
    $type=$store['platform'];
    $package=aff_connector_package($type,['VP3_CLIENT_ID'=>$store['client'],'VP3_APP_URL'=>agent_commerce_absolute_url_v800('/affiliate-stores.php'),
        'VP3_REPORT_URL'=>agent_commerce_absolute_url_v800('/affiliate-report.php?store='.$store['id'])]);
    header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="vp3-affiliate-'.$type.'.zip"');echo $package;exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!verify_csrf()){http_response_code(403);exit;}
    try{
        if(($_POST['action']??'')==='disable'){
            $id=(string)$_POST['id'];
            ad_tx($db,static function()use($db,$brand,$id){
                if(!ad_row($db,'SELECT id FROM vp3_aff_stores WHERE brand=? AND id=?'.ad_lock($db),[$brand,$id]))return;
                ad_query($db,"UPDATE vp3_aff_stores SET active=0,secret='' WHERE id=?",[$id]);
                ad_query($db,'DELETE FROM vp3_aff_probes WHERE store=?',[$id]);
            });
            redirect(url('/affiliate-stores.php'));
        }
        $kind=(string)($_POST['platform']??'');if(!in_array($kind,['direct','woocommerce','shopify'],true))throw new InvalidArgumentException('Choose a store type.');
        $host=aff_host((string)($_POST['host']??''));
        $shop='';$client='';$secret=bin2hex(random_bytes(32));
        if($kind==='shopify'){
            $shop=aff_host((string)$_POST['shop']);$secret=trim((string)$_POST['secret']);$client=trim((string)$_POST['client']);
            if(!preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/D',$shop)||!preg_match('/^[a-zA-Z0-9_-]{20,100}$/D',$secret)||!preg_match('/^[a-zA-Z0-9]{16,100}$/D',$client))throw new InvalidArgumentException('Enter the credentials for this store’s custom Shopify app.');
        }
        $id=ad_tx($db,static function()use($db,$brand,$kind,$host,$shop,$client,$secret){
            $row=ad_row($db,'SELECT id,active FROM vp3_aff_stores WHERE brand=? AND platform=? AND host=?'.ad_lock($db),[$brand,$kind,$host]);
            if(!empty($row['active']))throw new DomainException('Disconnect the current credentials before replacing them.');
            $cipher=agent_commerce_encrypt_v800($secret);
            if($row){ad_query($db,'UPDATE vp3_aff_stores SET shop=?,client=?,secret=?,active=1 WHERE id=?',[$shop,$client,$cipher,$row['id']]);return $row['id'];}
            $id=ad_id();ad_query($db,'INSERT INTO vp3_aff_stores VALUES(?,?,?,?,?,?,?,1)',[$id,$brand,$kind,$host,$shop,$client,$cipher]);return $id;
        });
        if($kind!=='shopify')$issued=$secret;
    }catch(Throwable $e){$error=$e instanceof PDOException?'The connection could not be saved.':$e->getMessage();}
}
$stores=ad_query($db,'SELECT id,host,platform,active FROM vp3_aff_stores WHERE brand=? ORDER BY host',[$brand]);
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 affiliate stores</title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"><main><a href="<?=e(url('/commerce.php'))?>">Commerce</a> · <a href="<?=e(url('/advertising.php'))?>">Advertising Specialist</a>
<h1>Affiliate stores</h1><p>VP3 Shop reports directly. Connect an external store to report paid orders and merchandise refunds in USD.</p>
<?php if($error):?><p role="alert"><?=e($error)?></p><?php endif;?>
<?php if($issued):?><p>Copy this signing key into the store. It is shown once.</p><code><?=e($issued)?></code><?php endif;?>
<?php if(getenv('VP3_SHOPIFY_CLIENT_ID')&&getenv('VP3_SHOPIFY_CLIENT_SECRET')):?><form method="post" action="<?=e(url('/affiliate-shopify.php'))?>"><?=csrf_field()?><label>Shopify store domain<input name="shop" required placeholder="your-store.myshopify.com"></label><button>Connect Shopify</button></form><?php endif;?>
<form method="post"><?=csrf_field()?><label>Platform<select name="platform"><option value="woocommerce">WooCommerce</option><option value="shopify">Shopify custom app</option><option value="direct">Custom storefront</option></select></label>
<label>Storefront hostname<input name="host" required placeholder="shop.example.com"></label>
<details><summary>Shopify custom app credentials</summary><label>Shop domain<input name="shop" placeholder="merchant.myshopify.com"></label><label>Client ID<input name="client"></label><label>App secret<input type="password" name="secret" autocomplete="off"></label></details>
<button>Connect store</button></form>
<?php foreach($stores as $s):?><section><h2><?=e($s['host'])?></h2><p><?=e($s['platform'])?> · <?=$s['active']?'Connected':'Disconnected'?></p><p><a href="<?=e(url('/affiliate-trace.php?store='.$s['id']))?>">Purchase trace</a><?php if($s['active']&&in_array($s['platform'],['woocommerce','direct'],true)):?> · <a href="<?=e(url('/affiliate-trace.php?store='.$s['id'].'&test=1'))?>">Test store connection</a><?php endif;?></p><?php if($s['active']):?>
<?php if($s['platform']!=='shopify_app'):?><label>Reporting URL<input readonly value="<?=e(agent_commerce_absolute_url_v800('/affiliate-report.php?store='.$s['id']))?>"></label><?php endif;?>
<?php if(in_array($s['platform'],['woocommerce','shopify'],true)):?><a href="?package=<?=e($s['id'])?>">Download <?=$s['platform']==='shopify'?'configured Shopify app':'WooCommerce plugin'?></a><?php endif;?>
<?php if($s['platform']==='woocommerce'):?><p>In WordPress, upload and activate the ZIP under Plugins. Enter the reporting URL and signing key in WooCommerce → VP3 Affiliate.</p><?php elseif($s['platform']==='shopify_app'):?><p>In Shopify, enable VP3 affiliate tracking under Themes → Customize → App embeds.</p><?php elseif($s['platform']==='shopify'):?><p>Deploy the downloaded project with Shopify CLI, install the app on your store, then enable its theme app embed. Setup instructions are in the ZIP.</p><?php else:?><p><a href="<?=e(url('/integrations/affiliate-reporting.txt'))?>">Purchase and refund reporting contract</a></p><?php endif;?>
<form method="post"><?=csrf_field()?><input type="hidden" name="id" value="<?=e($s['id'])?>"><button name="action" value="disable">Disconnect</button></form><?php endif;?></section><?php endforeach;?>
<h2>Affiliate orders</h2><p><a href="<?=e(url('/affiliate-trace.php?store=native'))?>">VP3 Shop purchase trace</a></p><?php foreach(ad_query($db,'SELECT o.* FROM vp3_aff_orders o JOIN vp3_ad_placements p ON p.id=o.placement WHERE p.brand=? ORDER BY o.updated DESC LIMIT 100',[$brand]) as $o):?><p><a href="<?=e(url('/affiliate-trace.php?'.http_build_query(['store'=>$o['store'],'q'=>$o['order_ref']])))?>"><?=e($o['order_ref'])?></a> · Eligible $<?=number_format($o['eligible']/100,2)?> · Refunded $<?=number_format($o['returned']/100,2)?> · Commission $<?=number_format($o['commission']/100,2)?> · Due $<?=number_format(($o['commission']-$o['funded'])/100,2)?></p><?php endforeach;?></main></html>
