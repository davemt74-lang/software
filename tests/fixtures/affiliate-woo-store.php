<?php
// CLI driver for an isolated WooCommerce store. Shopper checkout itself runs over the Store API.
if(PHP_SAPI!=='cli'||!getenv('VP3_TEST_WORDPRESS_ROOT'))exit(2);
define('DISABLE_WP_CRON',true);
$_SERVER['HTTP_HOST']='testshop.example:18882';
require getenv('VP3_TEST_WORDPRESS_ROOT').'/wp-load.php';
$mode=$argv[1];
if($mode==='setup'){
    // Only the disposable integration store may call the loopback VP3 receiver.
    delete_transient('_wc_activation_redirect');
    update_option('woocommerce_onboarding_profile',['completed'=>true]);
    wp_mkdir_p(WPMU_PLUGIN_DIR);
    file_put_contents(WPMU_PLUGIN_DIR.'/vp3-ci-receiver.php', <<<'PLUGIN'
<?php
add_filter('pre_http_request',static function($response,$args,$url){
    return parse_url($url,PHP_URL_HOST)==='127.0.0.1'?$response:new WP_Error('fixture_offline','External requests disabled in this isolated store.');
},10,3);
$endpoint=(string)(get_option('vp3_affiliate_store',[])['endpoint']??'');
if(wp_get_environment_type()==='staging'&&parse_url($endpoint,PHP_URL_HOST)==='127.0.0.1'){
    add_filter('http_request_host_is_external',static fn($allowed,$host)=>$host==='127.0.0.1'||$allowed,10,2);
    add_filter('http_allowed_safe_ports',static fn($ports)=>array_merge($ports,[(int)parse_url($endpoint,PHP_URL_PORT)]));
}
PLUGIN
    );
    update_option('home','http://testshop.example:18882');
    update_option('siteurl','http://testshop.example:18882');
    update_option('woocommerce_coming_soon','no');
    update_option('woocommerce_enable_guest_checkout','yes');
    update_option('woocommerce_bacs_settings',['enabled'=>'yes','title'=>'Test bank transfer']);
    $product=new WC_Product_Simple();
    $product->set_name('Affiliate shirt');$product->set_regular_price('100.00');
    $product->set_virtual(true);$product->set_tax_status('none');$product->set_status('publish');$product->save();
    echo $product->get_id();exit;
}
$config=json_decode(getenv('VP3_WOO_REPORT_CONFIG'),true,16,JSON_THROW_ON_ERROR);
if(parse_url($config['endpoint'],PHP_URL_HOST)!=='127.0.0.1')throw new RuntimeException('Expected the isolated VP3 receiver.');
update_option('vp3_affiliate_store',$config,false);
add_filter('http_request_host_is_external',static fn($allowed,$host)=>$host==='127.0.0.1'||$allowed,10,2);
add_filter('http_allowed_safe_ports',static fn($ports)=>array_merge($ports,[(int)parse_url($config['endpoint'],PHP_URL_PORT)]));
if(str_starts_with($mode,'private-')){
    require_once ABSPATH.'wp-admin/includes/user.php';
    $admins=get_users(['role'=>'administrator','number'=>1]);wp_set_current_user($admins[0]->ID);
    if($mode==='private-session'){
        $expires=time()+900;$id=$admins[0]->ID;
        $token=WP_Session_Tokens::get_instance($id)->create($expires);
        echo wp_json_encode([AUTH_COOKIE=>wp_generate_auth_cookie($id,$expires,'auth',$token),
            LOGGED_IN_COOKIE=>wp_generate_auth_cookie($id,$expires,'logged_in',$token)]);
        exit;
    }
    parse_str(parse_url($argv[2],PHP_URL_QUERY),$params);
    if($mode==='private-denied'){
        try{vp3wc_private_order($params,'view');}catch(RuntimeException){echo 'denied';exit;}
        throw new RuntimeException('Test checkout was available in production.');
    }
    [$product,$order]=vp3wc_private_order($params,substr($mode,8));
    if($order&&($order->get_payment_method()!==''||$order->get_created_via()!=='vp3_private_test'))throw new RuntimeException('Expected gateway-free staging order.');
    echo $order?$order->get_id():'ready';exit;
}
if($mode==='probe'){echo vp3wc_test_connection();exit;}
$order=wc_get_order((int)$argv[2]);
if(!$order||$order->get_meta('_vp3_affiliate_click')!==$argv[3])throw new RuntimeException('Store checkout lost attribution.');
if($mode==='pay'){
    if($order->get_date_paid())throw new RuntimeException('Expected an unpaid checkout.');
    if(!$order->payment_complete('isolated-woo-payment'))throw new RuntimeException('Test payment failed.');
}elseif($mode==='refund'){
    $amount=(int)$argv[4];$item=array_key_first($order->get_items());
    $refund=wc_create_refund(['order_id'=>$order->get_id(),'amount'=>$amount,'refund_payment'=>false,'line_items'=>[$item=>['qty'=>0,'refund_total'=>$amount,'refund_tax'=>[]]]]);
    if(is_wp_error($refund))throw new RuntimeException($refund->get_error_message());
}else throw new RuntimeException('Unknown test stage.');
$jobs=as_get_scheduled_actions(['hook'=>'vp3_affiliate_send_order','group'=>'vp3-affiliate','status'=>'pending','per_page'=>100]);
$sent=0;
foreach($jobs as $id=>$job)if((int)($job->get_args()[0]??0)===$order->get_id()){
    ActionScheduler::runner()->process_action($id,'VP3 checkout test');$sent++;
}
if(!$sent)throw new RuntimeException('WooCommerce did not enqueue a report.');
