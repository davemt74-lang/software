<?php
/**
 * Plugin Name: VP3 Affiliate for WooCommerce
 * Description: Carries VP3 affiliate clicks through checkout and reports paid merchandise and refunds to VP3.
 * Version: 1.0.0
 * Requires Plugins: woocommerce
 * Requires PHP: 8.1
 */
defined('ABSPATH') || exit;

add_action('before_woocommerce_init',static function(){
    if(class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)){
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables',__FILE__,true);
    }
});
add_action('admin_menu',static function(){
    add_submenu_page('woocommerce','VP3 Affiliate','VP3 Affiliate','manage_woocommerce','vp3-affiliate','vp3wc_settings');
});
function vp3wc_settings(): void {
    if(!current_user_can('manage_woocommerce'))return;
    $config=get_option('vp3_affiliate_store',[]);
    if(isset($_POST['vp3wc_save'])){
        check_admin_referer('vp3wc_settings');
        $endpoint=esc_url_raw(wp_unslash($_POST['endpoint']??''));
        $key=sanitize_text_field(wp_unslash($_POST['secret']??''))?:($config['secret']??'');
        parse_str((string)wp_parse_url($endpoint,PHP_URL_QUERY),$params);
        if(wp_parse_url($endpoint,PHP_URL_SCHEME)==='https'&&preg_match('/^[a-f0-9]{32}$/D',$params['store']??'')&&preg_match('/^[a-f0-9]{64}$/D',$key)){
            $config=['endpoint'=>$endpoint,'id'=>$params['store'],'secret'=>$key];
            update_option('vp3_affiliate_store',$config,false);echo '<p>VP3 settings saved.</p>';
        }else echo '<p>Enter the HTTPS reporting URL and signing key provided by VP3 Commerce.</p>';
    }
    ?><div class="wrap"><h1>VP3 Affiliate</h1><form method="post"><?php wp_nonce_field('vp3wc_settings'); ?>
    <p><label>Reporting URL <input class="regular-text" name="endpoint" type="url" required value="<?=esc_attr($config['endpoint']??'')?>"></label></p>
    <p><label>Signing key <input class="regular-text" name="secret" type="password" autocomplete="new-password" placeholder="<?=empty($config['secret'])?'':'Current key saved'?>"></label></p>
    <button class="button button-primary" name="vp3wc_save" value="1">Save connection</button></form></div><?php
}
add_action('template_redirect',static function(){
    $click=wp_unslash($_GET['vp3_click']??'');
    if(is_string($click)&&preg_match('/^[a-f0-9]{32}$/D',$click)&&!headers_sent()){
        wc_setcookie('vp3_affiliate_click',$click,time()+7*DAY_IN_SECONDS,is_ssl(),true);
    }
});
function vp3wc_attach($order): void {
    $click=$_COOKIE['vp3_affiliate_click']??'';
    if(!$order->get_meta('_vp3_affiliate_click')&&is_string($click)&&preg_match('/^[a-f0-9]{32}$/D',$click))$order->update_meta_data('_vp3_affiliate_click',$click);
}
add_action('woocommerce_checkout_create_order','vp3wc_attach',10,1);
add_action('woocommerce_store_api_checkout_update_order_from_request','vp3wc_attach',10,1);

function vp3wc_queue($id): void {
    $order=wc_get_order($id);
    if(!$order||!$order->get_meta('_vp3_affiliate_click'))return;
    as_enqueue_async_action('vp3_affiliate_send_order',[(int)$id,0],'vp3-affiliate');
}
add_action('woocommerce_payment_complete','vp3wc_queue');
add_action('woocommerce_order_status_processing','vp3wc_queue');
add_action('woocommerce_order_status_completed','vp3wc_queue');
add_action('woocommerce_order_refunded','vp3wc_queue');

function vp3wc_snapshot($order): ?array {
    if(!$order->get_date_paid()||!$order->get_meta('_vp3_affiliate_click'))return null;
    $lines=[];$full=(float)$order->get_total()>0 && (int)round((float)$order->get_total_refunded()*100)>=(int)round((float)$order->get_total()*100);
    foreach($order->get_items() as $id=>$item){
        $eligible=(int)round(100*(float)$item->get_total());
        $refunded=$full?$eligible:abs((int)round(100*(float)$order->get_total_refunded_for_item($id)));
        $lines[]=['product'=>(string)$item->get_product_id(),'eligible'=>$eligible,'refunded'=>min($eligible,$refunded)];
    }
    if(!$full)foreach($order->get_refunds() as $refund){
        if((float)$refund->get_amount()>0&&!$refund->get_items(['line_item','shipping','fee']))throw new RuntimeException('Itemize partial refunds to reconcile eligible merchandise.');
    }
    return ['status'=>'paid','click'=>$order->get_meta('_vp3_affiliate_click'),'order'=>(string)$order->get_id(),'currency'=>$order->get_currency(),'lines'=>$lines];
}
add_action('vp3_affiliate_send_order',static function($id,$attempt){
    $order=wc_get_order($id);if(!$order)return;
    try{
        $body=vp3wc_snapshot($order);if(!$body)return;
        $config=get_option('vp3_affiliate_store',[]);if(empty($config['secret']))throw new RuntimeException('Configure VP3 Affiliate.');
        $raw=wp_json_encode($body);$time=(string)time();
        $signature=hash_hmac('sha256',$config['id'].'.'.$time.'.'.$raw,$config['secret']);
        $r=wp_safe_remote_post($config['endpoint'],['body'=>$raw,'timeout'=>12,'redirection'=>0,'headers'=>['Content-Type'=>'application/json','X-VP3-Timestamp'=>$time,'X-VP3-Signature'=>$signature]]);
        if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==204)throw new RuntimeException('VP3 did not confirm receipt.');
    }catch(Throwable $e){
        if($attempt<8)as_schedule_single_action(time()+min(6*HOUR_IN_SECONDS,60*(2**$attempt)),'vp3_affiliate_send_order',[(int)$id,$attempt+1],'vp3-affiliate');
        else $order->add_order_note('VP3 Affiliate needs review. Check the store connection and refund allocations, then use the order action to resend.');
        throw $e;
    }
},10,2);
add_filter('woocommerce_order_actions',static function($actions){$actions['vp3_affiliate_retry']='Resend VP3 affiliate report';return $actions;});
add_action('woocommerce_order_action_vp3_affiliate_retry',static function($order){vp3wc_queue($order->get_id());});
