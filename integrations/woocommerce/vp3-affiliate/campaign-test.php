<?php
defined('ABSPATH') || exit;

// A staff-only staging checkout. Never select or invoke a payment gateway.
function vp3wc_private_order(array $input,string $action): array {
    if(!current_user_can('manage_woocommerce')||!in_array(wp_get_environment_type(),['local','development','staging'],true))
        throw new RuntimeException('Open this link as a store manager on a staging WordPress installation.');
    $config=get_option('vp3_affiliate_store',[]);
    $test=(string)($input['vp3_test']??'');$item=(string)($input['product']??'');$expires=(string)($input['expires']??'');
    if(empty($config['secret'])||!preg_match('/^[a-f0-9]{32}$/D',$test)||!ctype_digit($item)||!ctype_digit($expires)||(int)$expires<time()
        ||!hash_equals(hash_hmac('sha256',implode('|',['vp3-test',$test,$item,$expires]),$config['secret']),(string)($input['sig']??'')))
        throw new RuntimeException('Reopen the private checkout from VP3.');
    $product=wc_get_product((int)$item);
    if(!$product||!$product->is_purchasable()||get_woocommerce_currency()!=='USD'||(float)$product->get_price()<=0)
        throw new RuntimeException('Choose a purchasable USD staging product with a price.');
    if(!in_array($action,['view','checkout','refund','resend'],true))throw new RuntimeException('Unknown test action.');
    global $wpdb;
    $key='vp3_private_'.$test;
    if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$key))!==1)throw new RuntimeException('The test order is being updated. Refresh to retry.');
    try{
        $id=wc_get_order_id_by_order_key($key);
        if(!$id){
            $matches=wc_get_orders(['limit'=>1,'return'=>'ids','type'=>'shop_order','meta_key'=>'_vp3_private_test','meta_value'=>$test]);
            // Older order stores may ignore meta query arguments. Verify the match before adopting it.
            if($matches&&wc_get_order($matches[0])->get_meta('_vp3_private_test')===$test)$id=$matches[0];
        }
        $order=$id?wc_get_order($id):null;
        if($order&&($order->get_meta('_vp3_private_test')!==$test||$order->get_meta('_vp3_test_store')!==$config['id']))throw new RuntimeException('This test order belongs to another connection.');
        if($action==='checkout'&&!$order){
            $order=new WC_Order();$order->set_order_key($key);$order->set_created_via('vp3_private_test');$order->set_currency('USD');
            $order->update_meta_data('_vp3_private_test',$test);$order->update_meta_data('_vp3_test_store',$config['id']);
            $order->add_product($product,1);$order->calculate_totals(false);$order->save();
        }
        if($action==='checkout'&&!$order->get_date_paid()&&!$order->has_status('refunded')){
            if(!$order->payment_complete('vp3-private-'.$test))throw new RuntimeException('Test payment confirmation failed.');
        }
        if($action==='refund'&&$order&&$order->get_date_paid()&&(float)$order->get_remaining_refund_amount()>0){
            $result=wc_create_refund(['order_id'=>$order->get_id(),'amount'=>$order->get_remaining_refund_amount(),'reason'=>'Private VP3 campaign test','refund_payment'=>false,'restock_items'=>false]);
            if(is_wp_error($result))throw new RuntimeException('WooCommerce could not record the test refund.');
            $order=wc_get_order($order->get_id());
        }
        if($action!=='view'&&$order&&$order->get_date_paid()){
            $gross=(int)round((float)$order->get_total()*100);$returned=(int)round((float)$order->get_total_refunded()*100);
            vp3wc_send_report(['type'=>'campaign_test','test'=>$test,'order'=>(string)$order->get_id(),'item'=>$item,'currency'=>'USD','gross'=>$gross,'returned'=>$returned]);
        }
        return [$product,$order];
    }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key));}
}

add_filter('woocommerce_can_reduce_order_stock',static function($allow,$order){return $order&&$order->get_created_via()==='vp3_private_test'?false:$allow;},10,2);
foreach(['new_order','customer_processing_order','customer_completed_order','customer_refunded_order','customer_on_hold_order'] as $type)
    add_filter('woocommerce_email_enabled_'.$type,static function($enabled,$object){
        return $object instanceof WC_Order&&$object->get_created_via()==='vp3_private_test'?false:$enabled;
    },10,2);

function vp3wc_test_checkout_screen(): void {
    $action='view';
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_admin_referer('vp3_private_'.sanitize_key($_GET['vp3_test']??''));$action=sanitize_key($_POST['vp3_action']??'');
    }
    echo '<div class="wrap"><h1>Private VP3 test checkout</h1>';
    try{
        [$product,$order]=vp3wc_private_order(wp_unslash($_GET),$action);
        echo '<p>'.esc_html($product->get_name()).' · '.wp_kses_post(wc_price($product->get_price())).'</p>';
        echo '<p>Staging order. No payment is collected. Commission is $0.</p>';
        if($order)echo '<p>Test order '.esc_html((string)$order->get_id()).' · '.esc_html(wc_get_order_status_name($order->get_status())).'</p>';
        echo '<form method="post">';wp_nonce_field('vp3_private_'.sanitize_key($_GET['vp3_test']));
        if(!$order||!$order->get_date_paid())echo '<button class="button button-primary" name="vp3_action" value="checkout">Complete test checkout</button>';
        elseif((float)$order->get_remaining_refund_amount()>0)echo '<button class="button" name="vp3_action" value="refund">Refund test order</button>';
        if($order)echo ' <button class="button" name="vp3_action" value="resend">Resend test report</button>';
        echo '</form>';
    }catch(Throwable $e){echo '<p role="alert">'.esc_html($e instanceof RuntimeException?$e->getMessage():'Test checkout could not finish. Refresh this page to retry.').'</p>';}
    echo '</div>';
}
