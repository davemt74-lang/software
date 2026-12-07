<?php
// Run inside a disposable WordPress installation with the shipped WooCommerce plugin ZIP.
define('DISABLE_WP_CRON', true);
$_SERVER['HTTP_HOST']='shop.example';
require getenv('VP3_TEST_WORDPRESS_ROOT').'/wp-load.php';
$root=getenv('VP3_AFF_REPO');
if(!function_exists('vp3wc_attach')||false===has_action('woocommerce_payment_complete','vp3wc_queue'))throw new RuntimeException('Missing VP3 checkout or payment hook. Active plugins: '.implode(', ',get_option('active_plugins',[])));
add_filter('pre_wp_mail','__return_true');
$scheduled=[];
add_action('action_scheduler_stored_action',static function($actionId)use(&$scheduled){
    $action=ActionScheduler::store()->fetch_action($actionId);
    if($action->get_hook()==='vp3_affiliate_send_order')$scheduled[]=$actionId;
});

$bridge=static function(string $mode,string $arg='',string $stdin='')use($root):string{
    $cmd=[PHP_BINARY,$root.'/tests/affiliate-network.php',$mode];if($arg!=='')$cmd[]=$arg;
    $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fwrite($pipes[0],$stdin);fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($proc)!==0)throw new RuntimeException($err.$out);
    return trim($out);
};
$product=new WC_Product_Simple();$product->set_name('VP3 shirt');$product->set_regular_price('100.00');$product->set_status('publish');$product->save();
$click=$bridge('--woo-setup',(string)$product->get_id());
if(!preg_match('/^[a-f0-9]{32}$/D',$click))throw new RuntimeException('Missing click');
update_option('vp3_affiliate_store',['id'=>str_repeat('a',32),'secret'=>str_repeat('b',64),'endpoint'=>'https://store-report.example/affiliate-report.php?store='.str_repeat('a',32)],false);
add_filter('pre_http_request',static function($response,$args,$url)use($bridge){
    if(!str_starts_with($url,'https://store-report.example/'))return $response;
    $bridge('--woo-receive','',wp_json_encode(['body'=>$args['body'],'headers'=>['timestamp'=>$args['headers']['X-VP3-Timestamp'],'signature'=>$args['headers']['X-VP3-Signature']]]));
    return ['headers'=>[],'body'=>'','response'=>['code'=>204,'message'=>'No Content'],'cookies'=>[]];
},10,3);
$_COOKIE['vp3_affiliate_click']=$click;
$order=wc_create_order();
$order->add_product($product,1);$order->set_currency('USD');$order->calculate_totals();
do_action('woocommerce_checkout_create_order',$order,[]);$order->save();$order->payment_complete('vp3-test-transaction');
if(!wc_get_order($order->get_id())->get_date_paid())throw new RuntimeException('Woo did not mark the order paid');
if(wc_get_order($order->get_id())->get_meta('_vp3_affiliate_click')!==$click)throw new RuntimeException('Woo checkout did not persist the click ID');
if(!$scheduled)throw new RuntimeException('No affiliate delivery queued: '.wp_json_encode(['paid_hook'=>did_action('woocommerce_payment_complete'),'status'=>$order->get_status(),'scheduler'=>did_action('action_scheduler_init'),'database_error'=>$GLOBALS['wpdb']->last_error]));
ActionScheduler::runner()->process_action($scheduled[0],'VP3 integration test');
echo $bridge('--woo-balance','1000')."\n";
$item=array_key_first($order->get_items());
foreach([25,75] as $amount){
    $refund=wc_create_refund(['order_id'=>$order->get_id(),'amount'=>$amount,'reason'=>'VP3 integration test',
        'refund_payment'=>false,'line_items'=>[$item=>['qty'=>0,'refund_total'=>$amount,'refund_tax'=>[]]]]);
    if(is_wp_error($refund))throw new RuntimeException($refund->get_error_message());
    do_action('vp3_affiliate_send_order',$order->get_id(),0);
    do_action('vp3_affiliate_send_order',$order->get_id(),0);
    echo $bridge('--woo-balance',$amount===25?'750':'0')."\n";
}
echo $bridge('--woo-verify')."\n";
