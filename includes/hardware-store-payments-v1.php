<?php
declare(strict_types=1);

require_once __DIR__.'/hardware-store-v1.php';
require_once __DIR__.'/hardware-owned-v1.php';
require_once __DIR__.'/hardware-store-recovery-v6.php';
if (!function_exists('billing_stripe_request')) require_once __DIR__.'/billing-stripe.php';

/** Hardware purchases share the platform Stripe transport, never subscription records. */
function vp3_hardware_store_payment_config_v1(): array
{
    global $config;
    $key=trim((string)getenv('STRIPE_SECRET_KEY'));
    if ($key==='') $key=trim((string)($config['billing']['stripe']['secret_key']??''));
    $secret=trim((string)getenv('VP3_HARDWARE_STRIPE_WEBHOOK_SECRET'));
    if ($secret==='') $secret=trim((string)($config['hardware_store']['stripe_webhook_secret']??''));
    return ['key'=>$key,'webhook_secret'=>$secret,'origin'=>rtrim((string)($config['site']['base_url']??''),'/'),
        'base_path'=>(string)($config['site']['base_path']??''),'live'=>str_starts_with($key,'sk_live_')||str_starts_with($key,'rk_live_')];
}

function vp3_hardware_store_payment_ready_v1(): bool
{
    $c=vp3_hardware_store_payment_config_v1();
    return preg_match('/\A(?:sk|rk)_(?:test|live)_[A-Za-z0-9_]+\z/D',$c['key'])===1
        && str_starts_with($c['webhook_secret'],'whsec_')
        && preg_match('#\Ahttps://[A-Za-z0-9.-]+(?::[0-9]{1,5})?\z#D',$c['origin'])===1
        && ($c['base_path']===''||preg_match('#\A/(?!/)[A-Za-z0-9_/-]*\z#D',$c['base_path'])===1);
}

function vp3_hardware_store_payment_install_v1(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new LogicException('Install hardware payments outside a transaction.');
    $options=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_store_payments_v1 (
        order_id CHAR(36) NOT NULL PRIMARY KEY,
        request_json LONGTEXT NOT NULL,
        request_sha256 CHAR(64) NOT NULL,
        credential_sha256 CHAR(64) NOT NULL,
        idempotency_key VARCHAR(190) NOT NULL UNIQUE,
        session_id VARCHAR(190) NULL UNIQUE,
        livemode SMALLINT NOT NULL,
        expires_at BIGINT NOT NULL,
        refunded_cents BIGINT NOT NULL DEFAULT 0,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL,
        FOREIGN KEY (order_id) REFERENCES vp3_hardware_store_orders_v1(id)
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_store_webhooks_v1 (
        event_id VARCHAR(190) NOT NULL PRIMARY KEY,
        order_id CHAR(36) NOT NULL,
        payload_sha256 CHAR(64) NOT NULL,
        event_type VARCHAR(100) NOT NULL,
        created_at BIGINT NOT NULL,
        FOREIGN KEY (order_id) REFERENCES vp3_hardware_store_orders_v1(id)
    )".$options);
}

function vp3_hardware_store_payment_ready_schema_v1(PDO $pdo): bool
{
    try {
        return $pdo->query('SELECT order_id,request_json,request_sha256,credential_sha256,idempotency_key,session_id,livemode,expires_at,refunded_cents,created_at,updated_at FROM vp3_hardware_store_payments_v1 WHERE 1=0')!==false
            && $pdo->query('SELECT event_id,order_id,payload_sha256,event_type,created_at FROM vp3_hardware_store_webhooks_v1 WHERE 1=0')!==false;
    } catch (PDOException) { return false; }
}

function vp3_hardware_store_payment_row_v1(PDO $pdo,string $id): ?array
{
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_store_payments_v1 WHERE order_id=?');
    $q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_hardware_store_payment_json_v1(string $json): array
{
    $value=json_decode($json,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($value)||array_is_list($value)) throw new RuntimeException('The saved payment record needs review.',409);
    return $value;
}

function vp3_hardware_store_checkout_parameters_v1(array $order,array $settings,int $expires): array
{
    $snapshot=vp3_hardware_store_payment_json_v1((string)$order['snapshot_json']);
    $configuration=vp3_hardware_store_payment_config_v1();
    $return=$configuration['origin'].rtrim($configuration['base_path'],'/').'/chat.php?hardware_store=1&hardware_store_tab=orders&hardware_order_id='.rawurlencode($order['id']);
    $params=['mode'=>'payment','payment_method_types'=>['card'],'client_reference_id'=>$order['id'],
        'success_url'=>$return.'&checkout=returned','cancel_url'=>$return.'&checkout=cancelled',
        'expires_at'=>$expires,'customer_email'=>$order['email'],
        'billing_address_collection'=>'required','shipping_address_collection'=>['allowed_countries'=>empty($settings['rates'])?$settings['allowed_countries']:[json_decode($order['shipping_json'],true,16,JSON_THROW_ON_ERROR)['country']]],
        'automatic_tax'=>['enabled'=>$settings['tax_mode']==='stripe_automatic'],
        'metadata'=>['vp3_purpose'=>'hardware_store_v1','vp3_order_id'=>$order['id'],
            'vp3_owner_id'=>(string)$order['owner_user_id'],'vp3_snapshot_sha256'=>hash('sha256',$order['snapshot_json'])],
        'line_items'=>[],
        'shipping_options'=>[['shipping_rate_data'=>['type'=>'fixed_amount','display_name'=>'Shipping',
            'fixed_amount'=>['amount'=>(int)$order['shipping_cents'],'currency'=>$order['currency']],
            'tax_behavior'=>'exclusive']]]];
    $items=$snapshot['items']??[];
    if (!$items||count($items)>VP3_HARDWARE_STORE_MAX_LINES_V1) throw new RuntimeException('Review the items in this order.',409);
    $subtotal=0;
    foreach ($items as $item) {
        $quantity=$item['quantity']??null;$amount=$item['unit_price_cents']??null;
        if (!is_int($quantity)||$quantity<1||$quantity>99||!is_int($amount)||$amount<1||$amount>99999999
            ||$amount>intdiv(99999999,$quantity)) throw new RuntimeException('Review the saved item price and quantity.',409);
        $subtotal+=$quantity*$amount;
        $params['line_items'][]=['quantity'=>$quantity,'price_data'=>['currency'=>$order['currency'],'unit_amount'=>$amount,
            'tax_behavior'=>'exclusive','product_data'=>['name'=>(string)$item['title'],'metadata'=>[
                'vp3_product_id'=>(string)$item['product_id'],'vp3_product_revision'=>(string)$item['product_revision'],'vp3_sku'=>(string)$item['sku']]]]];
    }
    if ($subtotal!==(int)$order['subtotal_cents']||$subtotal>99999999) throw new RuntimeException('The order total needs review.',409);
    $params['payment_intent_data']=['metadata'=>$params['metadata']];
    return $params;
}

/** The durable request and stock hold exist before any provider I/O. */
function vp3_hardware_store_checkout_v1(PDO $pdo,array $user,string $orderId,int $expectedRevision,?callable $transport=null): array
{
    if ($pdo->inTransaction()) throw new LogicException('Commit the order before starting payment checkout.');
    $user=vp3_hardware_store_scope_v1($pdo,$user);
    $orderId=vp3_hardware_id_v1($orderId);
    if (!vp3_hardware_store_payment_ready_v1()||!vp3_hardware_store_payment_ready_schema_v1($pdo)) {
        throw new RuntimeException('Hardware checkout is not configured yet. Your order is saved.',503);
    }
    $transport??='billing_stripe_request';$configuration=vp3_hardware_store_payment_config_v1();
    $attempt=vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$user,$orderId,$expectedRevision,$configuration):array{
        vp3_hardware_store_scope_v1($pdo,$user);
        $order=vp3_hardware_store_order_row_v1($pdo,$orderId,true);
        if ((int)$order['owner_user_id']!==(int)$user['id']) throw new RuntimeException('Order not found.',404);
        $saved=vp3_hardware_store_payment_row_v1($pdo,$orderId);
        if ($saved) {
            if (!hash_equals($saved['credential_sha256'],hash('sha256',$configuration['key']))) throw new RuntimeException('The payment account changed. An administrator must review this checkout.',409);
            return $saved;
        }
        if ((int)$order['revision']!==$expectedRevision) throw new RuntimeException('This order changed. Refresh it before checkout.',409);
        if ($order['kind']!==vp3_store_checkout_kind_v1()) throw new RuntimeException('Payment mode changed. Cancel and review this order again.',409);
        if ($order['payment_status']!=='unpaid'||($configuration['live']&&empty($order['stock_reserved']))||!empty($order['stock_released'])
            ||$order['fulfillment_status']==='cancelled') throw new RuntimeException('This order is not ready for payment.',409);
        if((int)$order['hold_expires_at']<=time())throw new RuntimeException('The inventory hold has expired. Review a fresh order.',409);
        $currentSettings=vp3_hardware_store_settings_v1($pdo);
        $snapshot=vp3_hardware_store_payment_json_v1($order['snapshot_json']);
        $settings=$snapshot['settings']??null;
        if (!is_array($settings)||empty($currentSettings['checkout_enabled'])||!in_array($settings['tax_mode']??'',['stripe_automatic','no_tax'],true)
            ||!is_array($settings['allowed_countries']??null)||!$settings['allowed_countries']) throw new RuntimeException('Hardware checkout is not available.',409);
        $expires=time()+3600;
        $params=vp3_hardware_store_checkout_parameters_v1($order,$settings,$expires);
        $json=json_encode($params,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $pdo->prepare('INSERT INTO vp3_hardware_store_payments_v1(order_id,request_json,request_sha256,credential_sha256,idempotency_key,livemode,expires_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([$orderId,$json,hash('sha256',$json),hash('sha256',$configuration['key']),'vp3-hardware-'.$orderId,(int)$configuration['live'],$expires,time(),time()]);
        $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET payment_status='pending',hold_expires_at=?,revision=revision+1,updated_at=? WHERE id=?")
            ->execute([$expires,time(),$orderId]);
        vp3_hardware_store_event_v1($pdo,$orderId,(int)$user['id'],'checkout_requested',[]);
        return vp3_hardware_store_payment_row_v1($pdo,$orderId);
    });
    $order=vp3_hardware_store_order_row_v1($pdo,$orderId);
    if (in_array($order['payment_status'],['paid','review_required','refunded'],true)) return ['order'=>vp3_hardware_store_order_view_v1($pdo,$order),'checkout_url'=>null];
    if (!empty($attempt['session_id'])) {
        $session=$transport('GET','checkout/sessions/'.rawurlencode($attempt['session_id']),[], '');
        vp3_hardware_store_session_binding_v1($order,$attempt,$session);
        if (($session['status']??'')!=='open') {
            vp3_hardware_store_reconcile_session_v1($pdo,$order,$attempt,$session,$transport);
            return ['order'=>vp3_hardware_store_order_view_v1($pdo,vp3_hardware_store_order_row_v1($pdo,$orderId)),'checkout_url'=>null];
        }
        return ['order'=>vp3_hardware_store_order_view_v1($pdo,$order),'checkout_url'=>vp3_hardware_store_checkout_url_v1($session['url']??null)];
    }
    // Never reuse a provider creation key after its original Session expiry.
    // An uncertain old result is held for reconciliation, not recreated or released.
    if ((int)$attempt['expires_at']<=time()+60) throw new RuntimeException('This checkout needs payment reconciliation before retrying. Contact VP3 with your order number.',409);
    $params=vp3_hardware_store_payment_json_v1($attempt['request_json']);
    if (!hash_equals($attempt['request_sha256'],hash('sha256',$attempt['request_json']))) throw new RuntimeException('The saved checkout request needs review.',409);
    try { $session=$transport('POST','checkout/sessions',$params,$attempt['idempotency_key']); }
    catch (Throwable $error) {
        error_log('VP3 hardware checkout pending ['.get_class($error).'].');
        throw new RuntimeException('Payment checkout could not be confirmed. Retry this saved order to safely recover the same checkout.',503);
    }
    vp3_hardware_store_session_binding_v1($order,$attempt,$session);
    $sessionId=(string)$session['id'];
    $url=($session['status']??'')==='open'?vp3_hardware_store_checkout_url_v1($session['url']??null):null;
    vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$orderId,$sessionId,$url):void{
        $current=vp3_hardware_store_order_row_v1($pdo,$orderId,true);
        $row=vp3_hardware_store_payment_row_v1($pdo,$orderId);
        if (!empty($row['session_id'])&&!hash_equals($row['session_id'],$sessionId)) throw new RuntimeException('A different checkout is already attached to this order.',409);
        $pdo->prepare('UPDATE vp3_hardware_store_payments_v1 SET session_id=?,updated_at=? WHERE order_id=?')->execute([$sessionId,time(),$orderId]);
        $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET stripe_session_id=?,checkout_url=?,updated_at=? WHERE id=?')->execute([$sessionId,$url,time(),$orderId]);
    });
    $order=vp3_hardware_store_order_row_v1($pdo,$orderId);
    if (($session['status']??'')!=='open') vp3_hardware_store_reconcile_session_v1($pdo,$order,vp3_hardware_store_payment_row_v1($pdo,$orderId),$session,$transport);
    return ['order'=>vp3_hardware_store_order_view_v1($pdo,vp3_hardware_store_order_row_v1($pdo,$orderId)),'checkout_url'=>$url];
}

function vp3_hardware_store_checkout_url_v1(mixed $url): string
{
    $parts=is_string($url)?parse_url($url):false;
    if (!is_string($url)||strlen($url)>4096||!is_array($parts)||($parts['scheme']??'')!=='https'
        ||($parts['host']??'')!=='checkout.stripe.com'||isset($parts['user'])||isset($parts['pass'])||isset($parts['port'])
        ||!str_starts_with($parts['path']??'','/')||preg_match('/[\x00-\x20\x7f]/',$url)) {
        throw new RuntimeException('Stripe did not return a valid checkout address.',503);
    }
    return $url;
}

/** A buyer may cancel an unpaid order; only a confirmed provider expiry frees its stock. */
function vp3_hardware_store_cancel_checkout_v1(PDO $pdo,array $user,string $orderId,int $expectedRevision,?callable $transport=null): array
{
    if ($pdo->inTransaction()) throw new LogicException('Cancel checkout outside a caller transaction.');
    $user=vp3_hardware_store_scope_v1($pdo,$user);$orderId=vp3_hardware_id_v1($orderId);
    $order=vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$user,$orderId,$expectedRevision):array{
        vp3_hardware_store_scope_v1($pdo,$user);
        $order=vp3_hardware_store_order_row_v1($pdo,$orderId,true);
        if ((int)$order['owner_user_id']!==(int)$user['id']) throw new RuntimeException('Order not found.',404);
        if ($order['fulfillment_status']==='cancelled') return $order;
        if ((int)$order['revision']!==$expectedRevision) throw new RuntimeException('This order changed. Refresh before cancelling.',409);
        if ($order['kind']==='quote'&&$order['fulfillment_status']==='accepted')throw new RuntimeException('Manage the linked purchase to cancel payment.',409);
        if (!in_array($order['payment_status'],['unpaid','pending','failed','expired'],true)) throw new RuntimeException('This payment needs administrator review before cancellation.',409);
        if (!vp3_hardware_store_payment_row_v1($pdo,$orderId)) {
            vp3_hardware_store_release_stock_v1($pdo,$order,'buyer_cancelled');
            $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET fulfillment_status='cancelled',revision=revision+1,updated_at=? WHERE id=?")->execute([time(),$orderId]);
            vp3_hardware_store_event_v1($pdo,$orderId,(int)$user['id'],'buyer_cancelled',[]);
            return vp3_hardware_store_order_row_v1($pdo,$orderId);
        }
        return $order;
    });
    if ($order['fulfillment_status']==='cancelled') return ['order'=>vp3_hardware_store_order_view_v1($pdo,$order)];
    if (!vp3_hardware_store_payment_ready_v1()) throw new RuntimeException('Payment reconciliation is unavailable. Your reservation is retained.',503);
    $transport??='billing_stripe_request';$attempt=vp3_hardware_store_payment_row_v1($pdo,$orderId);
    if (empty($attempt['session_id'])) {
        // Recover an uncertain create using the original immutable request first.
        vp3_hardware_store_checkout_v1($pdo,$user,$orderId,(int)$order['revision'],$transport);
        $attempt=vp3_hardware_store_payment_row_v1($pdo,$orderId);
        $order=vp3_hardware_store_order_row_v1($pdo,$orderId);
    }
    if (empty($attempt['session_id'])) throw new RuntimeException('Payment reconciliation is required before cancellation.',409);
    $session=$transport('GET','checkout/sessions/'.rawurlencode($attempt['session_id']),[], '');
    vp3_hardware_store_session_binding_v1($order,$attempt,$session);
    if (($session['status']??'')==='open') {
        try { $session=$transport('POST','checkout/sessions/'.rawurlencode($attempt['session_id']).'/expire',[],'vp3-hardware-expire-'.$attempt['session_id']); }
        catch (Throwable) { $session=$transport('GET','checkout/sessions/'.rawurlencode($attempt['session_id']),[], ''); }
    }
    vp3_hardware_store_reconcile_session_v1($pdo,$order,$attempt,$session,$transport);
    $order=vp3_hardware_store_order_row_v1($pdo,$orderId);
    if ($order['payment_status']==='pending') throw new RuntimeException('The payment is still being confirmed. Try refreshing the order before cancelling.',409);
    return ['order'=>vp3_hardware_store_order_view_v1($pdo,$order)];
}

function vp3_hardware_store_session_binding_v1(array $order,array $attempt,array $session): void
{
    $id=$session['id']??null;$metadata=$session['metadata']??[];
    if (!is_string($id)||preg_match('/\Acs_(?:test_|live_)?[A-Za-z0-9_]+\z/D',$id)!==1
        ||(!empty($attempt['session_id'])&&!hash_equals($attempt['session_id'],$id))
        ||($session['object']??'')!=='checkout.session'||($session['mode']??'')!=='payment'
        ||($order['kind']==='test'&&!empty($attempt['livemode']))
        ||!is_bool($session['livemode']??null)||(int)$session['livemode']!==(int)$attempt['livemode']
        ||($session['client_reference_id']??'')!==$order['id']||($metadata['vp3_purpose']??'')!=='hardware_store_v1'
        ||($metadata['vp3_order_id']??'')!==$order['id']||($metadata['vp3_owner_id']??'')!==(string)$order['owner_user_id']
        ||!hash_equals(hash('sha256',$order['snapshot_json']),(string)($metadata['vp3_snapshot_sha256']??''))) {
        throw new RuntimeException('The payment does not match this hardware order.',409);
    }
}

/** Provider-retrieved line items must exactly match the immutable purchase. */
function vp3_hardware_store_payment_lines_v1(array $order,array $lines): void
{
    if (!is_array($lines['data']??null)||!empty($lines['has_more'])) throw new RuntimeException('Payment line items are incomplete.',409);
    $snapshot=vp3_hardware_store_payment_json_v1($order['snapshot_json']);$expected=[];$actual=[];
    foreach ($snapshot['items'] as $item) {
        $key=(string)$item['product_id'].'|'.(string)$item['product_revision'].'|'.(string)$item['sku'].'|'.(int)$item['unit_price_cents'];
        $expected[$key]=($expected[$key]??0)+(int)$item['quantity'];
    }
    foreach ($lines['data'] as $line) {
        $price=$line['price']??[];$product=$price['product']??[];
        if (!is_array($product)||!is_array($product['metadata']??null)||($price['currency']??'')!==$order['currency']
            ||!is_int($price['unit_amount']??null)||!is_int($line['quantity']??null)||$line['quantity']<1
            ||($line['amount_subtotal']??null)!==$price['unit_amount']*$line['quantity']) throw new RuntimeException('A payment item does not match the order.',409);
        $m=$product['metadata'];$key=(string)($m['vp3_product_id']??'').'|'.(string)($m['vp3_product_revision']??'').'|'.(string)($m['vp3_sku']??'').'|'.$price['unit_amount'];
        $actual[$key]=($actual[$key]??0)+$line['quantity'];
    }
    ksort($expected);ksort($actual);
    if ($expected!==$actual) throw new RuntimeException('The purchased items do not match the order.',409);
}

function vp3_hardware_store_paid_proof_v1(array $order,array $attempt,array $session,array $lines): array
{
    vp3_hardware_store_session_binding_v1($order,$attempt,$session);
    vp3_hardware_store_payment_lines_v1($order,$lines);
    $params=vp3_hardware_store_payment_json_v1($attempt['request_json']);
    $details=$session['total_details']??[];$tax=$details['amount_tax']??null;
    $payment=$session['payment_intent']??null;$paymentId=is_array($payment)?($payment['id']??null):$payment;
    if (($session['status']??'')!=='complete'||($session['payment_status']??'')!=='paid'
        ||($session['currency']??'')!==$order['currency']||($session['amount_subtotal']??null)!==(int)$order['subtotal_cents']
        ||($details['amount_shipping']??null)!==(int)$order['shipping_cents']||($details['amount_discount']??null)!==0
        ||!is_int($tax)||$tax<0||$tax>99999999||!is_int($session['amount_total']??null)
        ||$session['amount_total']!==(int)$order['subtotal_cents']+(int)$order['shipping_cents']+$tax
        ||!is_string($paymentId)||preg_match('/\Api_[A-Za-z0-9_]+\z/D',$paymentId)!==1) throw new RuntimeException('The paid amount does not match this hardware order.',409);
    if (!empty($params['automatic_tax']['enabled'])) {
        if (($session['automatic_tax']['enabled']??false)!==true||($session['automatic_tax']['status']??'')!=='complete') throw new RuntimeException('The final tax calculation needs review.',409);
    } elseif ($tax!==0) throw new RuntimeException('The tax amount does not match the approved checkout.',409);
    $shipping=$session['collected_information']['shipping_details']??$session['shipping_details']??null;
    $address=is_array($shipping)?($shipping['address']??null):null;
    if (!is_array($address)||!is_string($shipping['name']??null)||trim($shipping['name'])===''||strlen($shipping['name'])>300
        ||!in_array($address['country']??'', $params['shipping_address_collection']['allowed_countries'],true)
        ||!is_string($address['line1']??null)||trim($address['line1'])===''||!is_string($address['postal_code']??null)||trim($address['postal_code'])==='') {
        throw new RuntimeException('A valid shipping address is required before fulfillment.',409);
    }
    $clean=['name'=>trim($shipping['name'])];
    foreach (['line1','line2','city','state','postal_code','country'] as $key) {
        $value=$address[$key]??'';
        if ($value===null) $value='';
        if (!is_string($value)||strlen($value)>400||preg_match('/[\x00-\x1f\x7f]/',$value)) throw new RuntimeException('The shipping address needs review.',409);
        $clean[$key==='state'?'region':$key]=$value;
    }
    return ['payment_id'=>$paymentId,'tax_cents'=>$tax,'total_cents'=>$session['amount_total'],'shipping'=>$clean];
}

/** Current charge state prevents an older completion event from undoing a refund or dispute. */
function vp3_hardware_store_charge_proof_v1(array $order,array $attempt,array $proof,callable $transport): array
{
    $intent=$transport('GET','payment_intents/'.rawurlencode($proof['payment_id']),['expand'=>['latest_charge']],'');
    $metadata=$intent['metadata']??[];$charge=$intent['latest_charge']??null;
    if (($intent['id']??'')!==$proof['payment_id']||($intent['object']??'')!=='payment_intent'
        ||($intent['status']??'')!=='succeeded'||($intent['amount_received']??null)!==$proof['total_cents']
        ||($intent['currency']??'')!==$order['currency']||!is_bool($intent['livemode']??null)||(int)$intent['livemode']!==(int)$attempt['livemode']
        ||($metadata['vp3_purpose']??'')!=='hardware_store_v1'||($metadata['vp3_order_id']??'')!==$order['id']
        ||($metadata['vp3_owner_id']??'')!==(string)$order['owner_user_id']
        ||!hash_equals(hash('sha256',$order['snapshot_json']),(string)($metadata['vp3_snapshot_sha256']??''))
        ||!is_array($charge)||($charge['object']??'')!=='charge'||!is_string($charge['id']??null)
        ||preg_match('/\Ach_[A-Za-z0-9_]+\z/D',$charge['id'])!==1||($charge['payment_intent']??'')!==$proof['payment_id']
        ||($charge['amount']??null)!==$proof['total_cents']||($charge['currency']??'')!==$order['currency']
        ||!is_bool($charge['livemode']??null)||(int)$charge['livemode']!==(int)$attempt['livemode']
        ||($charge['paid']??false)!==true||($charge['captured']??false)!==true
        ||!is_int($charge['amount_refunded']??null)||$charge['amount_refunded']<0||$charge['amount_refunded']>$proof['total_cents']
        ||!is_bool($charge['disputed']??null)) throw new RuntimeException('The current payment receipt needs review.',409);
    return $proof+['refunded_cents'=>$charge['amount_refunded'],'disputed'=>$charge['disputed']];
}

/** Reconciliation is also used for a buyer's explicit refresh; redirects alone do nothing. */
function vp3_hardware_store_reconcile_session_v1(PDO $pdo,array $order,array $attempt,array $session,callable $transport,?array $event=null): void
{
    if ($pdo->inTransaction()) throw new LogicException('Reconcile payment outside a caller transaction.');
    vp3_hardware_store_session_binding_v1($order,$attempt,$session);
    $proof=null;
    if (($session['payment_status']??'')==='paid') {
        $lines=$transport('GET','checkout/sessions/'.rawurlencode($session['id']).'/line_items',['limit'=>100,'expand'=>['data.price.product']],'');
        $proof=vp3_hardware_store_charge_proof_v1($order,$attempt,vp3_hardware_store_paid_proof_v1($order,$attempt,$session,$lines),$transport);
    }
    vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$order,$attempt,$session,$proof,$event):void{
        $live=vp3_hardware_store_order_row_v1($pdo,$order['id'],true);
        $stored=vp3_hardware_store_payment_row_v1($pdo,$order['id']);
        vp3_hardware_store_session_binding_v1($live,$stored,$session);
        if ($event) {
            $q=$pdo->prepare('SELECT payload_sha256 FROM vp3_hardware_store_webhooks_v1 WHERE event_id=?');$q->execute([$event['id']]);$prior=$q->fetchColumn();
            if ($prior!==false) {
                if (!hash_equals((string)$prior,$event['hash'])) throw new RuntimeException('This event reference has different content.',409);
                return;
            }
        }
        if (empty($stored['session_id'])) {
            $pdo->prepare('UPDATE vp3_hardware_store_payments_v1 SET session_id=?,updated_at=? WHERE order_id=?')->execute([$session['id'],time(),$order['id']]);
            $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET stripe_session_id=?,updated_at=? WHERE id=?')->execute([$session['id'],time(),$order['id']]);
        }
        if ($proof) {
            if (!empty($live['stripe_payment_id'])&&!hash_equals($live['stripe_payment_id'],$proof['payment_id'])) throw new RuntimeException('A different payment is already attached to this order.',409);
            [$blocked,$cleared,$credited]=vp3_store_case_state_v6($pdo,$live,$stored,$proof,$event);
            $proof['disputed']=$blocked;
            if (!in_array($live['payment_status'],['paid','refunded','review_required'],true)) {
                $test=!(bool)$stored['livemode'];
                $late=!empty($live['stock_released'])||($live['kind']!=='test'&&empty($live['stock_reserved']))||$live['fulfillment_status']==='cancelled'
                    ||in_array($live['payment_status'],['expired','failed'],true);
                $reversed=$proof['refunded_cents']>0||$proof['disputed'];
                $fullyRefunded=$proof['refunded_cents']===$proof['total_cents'];
                if (!$late) {
                    // Pre-upgrade sandbox checkouts held real stock. Release that hold only.
                    if ($test) vp3_hardware_store_release_stock_v1($pdo,$live,'test_payment');
                    elseif ($fullyRefunded) vp3_hardware_store_release_stock_v1($pdo,$live,'refunded_before_fulfillment');
                    else vp3_hardware_store_consume_stock_v1($pdo,$live);
                }
                $status=$fullyRefunded?'refunded':(($late||$reversed)?'review_required':'paid');
                $fulfillment=$fullyRefunded?'cancelled':(($late||$reversed)?$live['fulfillment_status']:'processing');
                if($test){
                    $fulfillment='test_complete';
                    if($live['kind']!=='test')$pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET kind='test' WHERE id=?")->execute([$live['id']]);
                }
                $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET payment_status=?,fulfillment_status=?,stripe_payment_id=?,tax_cents=?,total_cents=?,shipping_json=?,paid_at=?,revision=revision+1,updated_at=? WHERE id=?')
                    ->execute([$status,$fulfillment,$proof['payment_id'],$proof['tax_cents'],$proof['total_cents'],json_encode($proof['shipping'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),time(),time(),$live['id']]);
                vp3_hardware_store_event_v1($pdo,$live['id'],0,$fullyRefunded?'payment_refunded':($reversed?'payment_review':($late?'late_payment_review':'payment_verified')),
                    ['total_cents'=>$proof['total_cents'],'currency'=>$live['currency'],'refunded_cents'=>$proof['refunded_cents'],'disputed'=>$proof['disputed']]);
            } elseif ($cleared&&$live['payment_status']==='review_required'){
                $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET payment_status='paid',revision=revision+1,updated_at=? WHERE id=?")->execute([time(),$live['id']]);
                vp3_hardware_store_event_v1($pdo,$live['id'],0,'payment_restored',['refunded_cents'=>$credited]);
            } elseif (!$cleared&&($proof['refunded_cents']>0||$proof['disputed'])) {
                $refunded=max((int)$stored['refunded_cents'],$proof['refunded_cents']);
                $status=$refunded===$proof['total_cents']?'refunded':'review_required';
                if ($live['payment_status']!==$status||$refunded!==(int)$stored['refunded_cents']) {
                    $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET payment_status=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$status,time(),$live['id']]);
                    vp3_hardware_store_event_v1($pdo,$live['id'],0,$status==='refunded'?'payment_refunded':'payment_review',['refunded_cents'=>$refunded,'disputed'=>$proof['disputed']]);
                }
            }
            $refunded=max((int)$stored['refunded_cents'],$proof['refunded_cents']);
            $pdo->prepare('UPDATE vp3_hardware_store_payments_v1 SET refunded_cents=?,updated_at=? WHERE order_id=?')->execute([$refunded,time(),$live['id']]);
            // The register consumes only the server-verified purchase snapshot.
            // Deploys awaiting Upgrade keep checkout working; owner reads backfill
            // these same verified orders after the additive storage is installed.
            if ($stored['livemode']&&vp3_hardware_owned_ready_v1($pdo)) vp3_hardware_owned_register_order_v1($pdo,$live['id']);
        } elseif ((($session['status']??'')==='expired'||(($event['type']??'')==='checkout.session.async_payment_failed'
            &&($session['status']??'')==='complete'&&($session['payment_status']??'')==='unpaid'))
            &&!in_array($live['payment_status'],['paid','refunded','review_required'],true)) {
            $status=($session['status']??'')==='expired'?'expired':'failed';
            if ($live['payment_status']!==$status) {
                vp3_hardware_store_release_stock_v1($pdo,$live,'checkout_'.$status);
                $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET payment_status=?,fulfillment_status='cancelled',revision=revision+1,updated_at=? WHERE id=?")->execute([$status,time(),$live['id']]);
                vp3_hardware_store_event_v1($pdo,$live['id'],0,'checkout_'.$status,[]);
            }
        }
        // An unpaid completion remains pending. A later verified paid event can advance it.
        if ($event) $pdo->prepare('INSERT INTO vp3_hardware_store_webhooks_v1(event_id,order_id,payload_sha256,event_type,created_at) VALUES(?,?,?,?,?)')->execute([$event['id'],$live['id'],$event['hash'],$event['type'],time()]);
    });
}

function vp3_hardware_store_verify_signature_v1(string $raw,string $header): bool
{
    return vp3_store_signature_matches_v1($raw,$header,vp3_hardware_store_payment_config_v1()['webhook_secret']);
}

function vp3_store_signature_matches_v1(string $raw,string $header,string $secret):bool
{
    if ($secret===''||$raw===''||strlen($header)>4096) return false;
    $timestamp=0;$signatures=[];
    foreach (explode(',',$header) as $part) {
        [$key,$value]=array_pad(explode('=',trim($part),2),2,'');
        if ($key==='t'&&ctype_digit($value)&&strlen($value)<=12) $timestamp=(int)$value;
        if ($key==='v1'&&preg_match('/\A[a-f0-9]{64}\z/iD',$value)===1) $signatures[]=strtolower($value);
    }
    if (!$timestamp||abs(time()-$timestamp)>300) return false;
    $expected=hash_hmac('sha256',$timestamp.'.'.$raw,$secret);
    foreach ($signatures as $signature) if (hash_equals($expected,$signature)) return true;
    return false;
}

function vp3_hardware_store_webhook_v1(PDO $pdo,string $raw,string $signature,?callable $transport=null): array
{
    if ($pdo->inTransaction()) throw new LogicException('Process payment events outside a caller transaction.');
    if (strlen($raw)>262144) throw new RuntimeException('Webhook payload is too large.',413);
    if (!vp3_hardware_store_verify_signature_v1($raw,$signature)) throw new RuntimeException('Webhook signature is invalid.',400);
    if (!vp3_hardware_store_payment_ready_schema_v1($pdo)) throw new RuntimeException('Payment storage is unavailable.',503);
    try { $event=vp3_hardware_store_payment_json_v1($raw); } catch (Throwable) { throw new RuntimeException('Invalid webhook payload.',400); }
    $id=$event['id']??null;$type=$event['type']??null;$object=$event['data']['object']??null;
    if (!is_string($id)||preg_match('/\Aevt_[A-Za-z0-9_]{1,180}\z/D',$id)!==1||!is_string($type)||!is_array($object)) throw new RuntimeException('Invalid webhook event.',400);
    $transport??='billing_stripe_request';
    if (in_array($type,['charge.refunded','charge.dispute.created','charge.dispute.closed'],true)) {
        return vp3_hardware_store_reversal_event_v1($pdo,$event,hash('sha256',$raw),$transport);
    }
    if (!in_array($type,['checkout.session.completed','checkout.session.async_payment_succeeded','checkout.session.async_payment_failed','checkout.session.expired'],true)) return ['received'=>true,'ignored'=>true];
    if (($object['metadata']['vp3_purpose']??'')!=='hardware_store_v1') return ['received'=>true,'ignored'=>true];
    try { $orderId=vp3_hardware_id_v1($object['metadata']['vp3_order_id']??null); } catch (Throwable) { throw new RuntimeException('Invalid order reference.',400); }
    $order=vp3_hardware_store_order_row_v1($pdo,$orderId);
    $attempt=vp3_hardware_store_payment_row_v1($pdo,$orderId);
    if (!$attempt) throw new RuntimeException('The checkout record is not available yet.',503);
    vp3_hardware_store_session_binding_v1($order,$attempt,$object);
    $hash=hash('sha256',$raw);$q=$pdo->prepare('SELECT payload_sha256 FROM vp3_hardware_store_webhooks_v1 WHERE event_id=?');$q->execute([$id]);$known=$q->fetchColumn();
    if ($known!==false) {
        if (!hash_equals((string)$known,$hash)) throw new RuntimeException('This event reference has different content.',409);
        return ['received'=>true,'duplicate'=>true];
    }
    $session=$transport('GET','checkout/sessions/'.rawurlencode($object['id']),[], '');
    vp3_hardware_store_reconcile_session_v1($pdo,$order,$attempt,$session,$transport,['id'=>$id,'type'=>$type,'hash'=>$hash]);
    return ['received'=>true];
}

function vp3_hardware_store_reversal_event_v1(PDO $pdo,array $event,string $hash,callable $transport): array
{
    $object=$event['data']['object'];$paymentId=$object['payment_intent']??null;
    if (!is_string($paymentId)) {
        // This module only creates PaymentIntent-backed card Checkouts. Older
        // unrelated platform charges have no hardware order to reconcile.
        if ($event['type']==='charge.refunded') return ['received'=>true,'ignored'=>true];
        $chargeId=$object['charge']??null;
        if (!is_string($chargeId)||preg_match('/\Ach_[A-Za-z0-9_]+\z/D',$chargeId)!==1) throw new RuntimeException('Invalid payment reversal reference.',400);
        $charge=$transport('GET','charges/'.rawurlencode($chargeId),[],'');$paymentId=$charge['payment_intent']??null;
    }
    if (!is_string($paymentId)||preg_match('/\Api_[A-Za-z0-9_]+\z/D',$paymentId)!==1) return ['received'=>true,'ignored'=>true];
    $intent=$transport('GET','payment_intents/'.rawurlencode($paymentId),['expand'=>['latest_charge']],'');
    if (($intent['metadata']['vp3_purpose']??'')!=='hardware_store_v1') return ['received'=>true,'ignored'=>true];
    $orderId=vp3_hardware_id_v1($intent['metadata']['vp3_order_id']??null);
    $order=vp3_hardware_store_order_row_v1($pdo,$orderId);$attempt=vp3_hardware_store_payment_row_v1($pdo,$orderId);
    if (!$attempt) throw new RuntimeException('The checkout record is not available yet.',503);
    if (!empty($attempt['session_id'])) $session=$transport('GET','checkout/sessions/'.rawurlencode($attempt['session_id']),[],'');
    else {
        $sessions=$transport('GET','checkout/sessions',['payment_intent'=>$paymentId,'limit'=>2],'');
        if (!is_array($sessions['data']??null)||count($sessions['data'])!==1||!empty($sessions['has_more'])) throw new RuntimeException('Payment reversal needs checkout reconciliation.',503);
        $session=$sessions['data'][0];
    }
    $sessionPayment=is_array($session['payment_intent']??null)?($session['payment_intent']['id']??null):($session['payment_intent']??null);
    if ($sessionPayment!==$paymentId) throw new RuntimeException('The reversal does not match this checkout.',409);
    $receipt=['id'=>$event['id'],'type'=>$event['type'],'hash'=>$hash];
    if(str_starts_with($event['type'],'charge.dispute.')){
        $did=$object['id']??'';
        if(!is_string($did)||!preg_match('/^dp_[a-zA-Z0-9_]{1,150}$/D',$did))throw new RuntimeException('Invalid dispute reference.',400);
        $state='open';
        if($event['type']==='charge.dispute.closed'){
            $fresh=$transport('GET','disputes/'.rawurlencode($did),[],'');
            if(($fresh['object']??null)!=='dispute'||($fresh['id']??null)!==$did||($fresh['payment_intent']??null)!==$paymentId||
                ($fresh['charge']??null)!==($intent['latest_charge']['id']??null)||($fresh['currency']??null)!==$order['currency']||
                ($fresh['livemode']??null)!==(bool)$attempt['livemode'])throw new RuntimeException('Recheck the original dispute.',409);
            $state=match($fresh['status']??''){'won'=>'won','lost'=>'lost',default=>'open'};
        }
        $receipt['dispute']=['id'=>$did,'status'=>$state];
    }
    vp3_hardware_store_reconcile_session_v1($pdo,$order,$attempt,$session,$transport,$receipt);
    return ['received'=>true];
}
