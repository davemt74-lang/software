<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/hardware-store-payments-v1.php';
// Simulate sellable inventory using a dummy mode prefix. All payment traffic uses the local fixture.
$config=['site'=>['base_url'=>'https://vp3.example.test'],'billing'=>['stripe'=>['secret_key'=>'rk_live_mock_only']],
    'hardware_store'=>['stripe_webhook_secret'=>'whsec_hardware_unit']];
putenv('STRIPE_SECRET_KEY');putenv('VP3_HARDWARE_STRIPE_WEBHOOK_SECRET');
$checks=0;$sequence=1;
function setting(string $key,mixed $default=null):mixed{return $default;}
function has_permission(string $key,array $user,bool $currentRead=false):bool{return in_array($key,['account.access','chat.access'],true)||($key==='admin.access'&&($user['role']??'')==='admin');}
function subscription_is_internal_admin(array $user):bool{return ($user['role']??'')==='admin';}
function vp3_participant_scope_v1():?array{return null;}
require __DIR__.'/fixtures/hardware-store-stripe-v4.php';

$dsn=getenv('VP3_TEST_MYSQL_DSN');
$pdo=$dsn?new PDO($dsn,getenv('VP3_TEST_MYSQL_USER'),getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]):new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($dsn)$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);
if($dsn){$database='hardware_payments_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE=utf8mb4_unicode_ci');register_shutdown_function(static fn()=>$pdo->exec('DROP DATABASE '.$database));$pdo->exec('USE '.$database);}else $pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL,role VARCHAR(20))');$pdo->exec("INSERT INTO users VALUES(1,1,'admin'),(2,1,'user'),(3,1,'user')");
$admin=['id'=>1,'role'=>'admin','is_active'=>1];$buyer=['id'=>2,'role'=>'user','is_active'=>1];$other=['id'=>3,'role'=>'user','is_active'=>1];
vp3_hardware_builds_install_v1($pdo);vp3_hardware_store_install_v1($pdo);vp3_hardware_store_payment_install_v1($pdo);vp3_hardware_store_payment_install_v1($pdo);
vp3_hardware_owned_install_v1($pdo);
hsp_check(vp3_hardware_store_payment_ready_schema_v1($pdo),'Hardware payment schema installs repeatedly without erasing data');
$settings=['checkout_enabled'=>true,'currency'=>'usd','allowed_countries'=>['US'],'shipping_cents'=>700,'tax_mode'=>'stripe_automatic','terms'=>'Fixture purchase terms.'];
hsp_request($pdo,$admin,'settings_save',['expected_revision'=>vp3_hardware_store_settings_v1($pdo)['revision'],'settings'=>$settings]);
$product=hsp_request($pdo,$admin,'product_save',['expected_revision'=>0,'product'=>['id'=>hsp_id(),'sku'=>'VP3-PAYMENT-FIXTURE','kind'=>'accessory','kit_id'=>'','title'=>'Verified fixture component',
    'description'=>'Test inventory only.','status'=>'published','availability'=>'in_stock','price_cents'=>4995,'stock_on_hand'=>50,'bom'=>[],'lead_time'=>'','ready'=>true]])['product'];
$provider=new HardwareStripeFixtureV1($pdo);
$order=hsp_order($pdo,$buyer,$product['id'],2);$id=$order['id'];$before=hsp_stock($pdo,$product['id']);
hsp_check($before===['on_hand'=>50,'reserved'=>2],'Checkout preparation reserves the reviewed quantity without counting a sale');
hsp_reject(fn()=>vp3_hardware_store_checkout_v1($pdo,$other,$id,1,$provider),'Another account cannot initiate checkout for this order',404);
$provider->loseNextCreate=true;
hsp_reject(fn()=>vp3_hardware_store_checkout_v1($pdo,$buyer,$id,1,$provider),'Unknown provider completion remains a recoverable error',503);
$attempt=vp3_hardware_store_payment_row_v1($pdo,$id);
hsp_check($attempt!==null&&$attempt['session_id']===null&&count($provider->sessions)===1,'An uncertain response preserves one durable attempt without inventing a confirmed session');
$recovered=vp3_hardware_store_checkout_v1($pdo,$buyer,$id,1,$provider);$sessionId=vp3_hardware_store_payment_row_v1($pdo,$id)['session_id'];
$posts=$provider->posts();
hsp_check(count($posts)===2&&$posts[0]===$posts[1]&&count($provider->sessions)===1,'Lost-response retry repeats the exact provider request and key, creating one session');
hsp_check(str_starts_with($recovered['checkout_url'],'https://checkout.stripe.com/')&&$recovered['order']['payment_status']==='pending','Recovered checkout is payable but remains unconfirmed locally');
$storedRequest=$posts[0]['params'];
hsp_check($storedRequest['line_items'][0]['price_data']['unit_amount']===4995&&$storedRequest['line_items'][0]['quantity']===2&&$storedRequest['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount']===700,'Provider amounts come from the saved server-side prices and shipping');
hsp_check($storedRequest['payment_method_types']===['card']&&$storedRequest['automatic_tax']['enabled']===true&&$storedRequest['shipping_address_collection']['allowed_countries']===['US'],'Checkout declares the supported payment method, configured tax and delivery countries');
hsp_check(!str_contains($attempt['request_json'],$config['billing']['stripe']['secret_key'])&&!str_contains($attempt['request_json'],'whsec_'),'Frozen requests and order records do not contain payment credentials');
$again=vp3_hardware_store_checkout_v1($pdo,$buyer,$id,1,$provider);
hsp_check($again['checkout_url']===$recovered['checkout_url']&&count($provider->posts())===2,'Resuming an open checkout retrieves the same session without another provider creation');
hsp_reject(fn()=>hsp_request($pdo,$admin,'order_update',['id'=>$id,'expected_revision'=>$again['order']['revision'],'fulfillment_status'=>'shipped','note'=>'','tracking_number'=>'TRACK-1','tracking_url'=>'https://carrier.example.test/TRACK-1']),'A pending order cannot be shipped',409);

$unpaid=hsp_event($provider->sessions[$sessionId],'unpaid_first');
$calls=count($provider->calls);
hsp_reject(fn()=>vp3_hardware_store_webhook_v1($pdo,$unpaid,'t='.time().',v1='.str_repeat('0',64),$provider),'Forged signatures are rejected before provider access',400);
hsp_reject(fn()=>vp3_hardware_store_webhook_v1($pdo,$unpaid,hsp_signature($unpaid,time()-301),$provider),'Stale signatures cannot replay a webhook',400);
hsp_check(count($provider->calls)===$calls,'Unauthenticated webhook payloads cause no provider requests');
hsp_deliver($pdo,$unpaid,$provider);
hsp_check(vp3_hardware_store_order_row_v1($pdo,$id)['payment_status']==='pending'&&hsp_stock($pdo,$product['id'])===$before,'Unpaid completion never ships or consumes reserved inventory');
hsp_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_owned_units_v1')->fetchColumn()===0,'An unpaid provider completion creates no owned hardware');
$provider->paid($sessionId,855);
$valid=$provider->sessions[$sessionId];
foreach(['total','currency','quantity','country','tax_status'] as $change){
    $provider->sessions[$sessionId]=$valid;
    switch($change){case 'total':$provider->sessions[$sessionId]['amount_total']++;break;case 'currency':$provider->sessions[$sessionId]['currency']='eur';break;
        case 'quantity':$provider->sessions[$sessionId]['_items'][0]['quantity']=1;break;case 'country':$provider->sessions[$sessionId]['shipping_details']['address']['country']='CA';break;
        case 'tax_status':$provider->sessions[$sessionId]['automatic_tax']['status']='requires_location_inputs';break;}
    $raw=hsp_event($valid,'bad_'.$change);
    hsp_reject(fn()=>hsp_deliver($pdo,$raw,$provider),'A retrieved payment with mismatched '.$change.' cannot settle the order',409);
    hsp_check(vp3_hardware_store_order_row_v1($pdo,$id)['payment_status']==='pending'&&hsp_stock($pdo,$product['id'])===$before,'Rejected '.$change.' evidence leaves order and inventory unchanged');
}
$provider->sessions[$sessionId]=$valid;
$paid=hsp_event($valid,'paid_success','checkout.session.async_payment_succeeded');hsp_deliver($pdo,$paid,$provider);
$paidRow=vp3_hardware_store_order_row_v1($pdo,$id);$paidView=vp3_hardware_store_order_view_v1($pdo,$paidRow);
hsp_check($paidRow['payment_status']==='paid'&&$paidRow['fulfillment_status']==='processing'&&(int)$paidRow['tax_cents']===855&&(int)$paidRow['total_cents']===11545,'Verified provider payment records final tax/total and enters fulfillment');
hsp_check($paidView['shipping']['region']==='AZ','Verified Stripe state is normalized to the canonical VP3 region field');
hsp_check(hsp_stock($pdo,$product['id'])===['on_hand'=>48,'reserved'=>0],'Verified payment consumes reserved inventory once');
$duplicate=hsp_deliver($pdo,$paid,$provider);hsp_deliver($pdo,hsp_event($valid,'paid_second_event'),$provider);
hsp_check(($duplicate['duplicate']??false)&&hsp_stock($pdo,$product['id'])===['on_hand'=>48,'reserved'=>0],'Duplicate deliveries and separate events for one payment do not consume stock twice');
$altered=json_decode($paid,true,32,JSON_THROW_ON_ERROR);$altered['extra']='changed';$altered=json_encode($altered,JSON_THROW_ON_ERROR);
hsp_reject(fn()=>hsp_deliver($pdo,$altered,$provider),'An already-used event ID cannot be reused with changed content',409);
$shipped=hsp_request($pdo,$admin,'order_update',['id'=>$id,'expected_revision'=>$paidView['revision'],'fulfillment_status'=>'shipped','note'=>'Packed and handed to the carrier.','tracking_number'=>'TRACK-1','tracking_url'=>'https://carrier.example.test/TRACK-1'])['order'];
hsp_check($shipped['fulfillment_status']==='shipped'&&$shipped['tracking_number']==='TRACK-1','Verified paid orders accept an actual shipment tracking record');
hsp_deliver($pdo,hsp_event($valid,'late_failure_event','checkout.session.async_payment_failed'),$provider);
hsp_check(vp3_hardware_store_order_row_v1($pdo,$id)['fulfillment_status']==='shipped','An old failure event cannot regress a currently paid shipment');

$expired=hsp_order($pdo,$buyer,$product['id']);$open=vp3_hardware_store_checkout_v1($pdo,$buyer,$expired['id'],1,$provider);$expiredId=vp3_hardware_store_payment_row_v1($pdo,$expired['id'])['session_id'];
$provider->sessions[$expiredId]['status']='expired';$provider->sessions[$expiredId]['expires_at']=time()-1;
$expiration=hsp_event($provider->sessions[$expiredId],'expiry_first','checkout.session.expired');hsp_deliver($pdo,$expiration,$provider);hsp_deliver($pdo,hsp_event($provider->sessions[$expiredId],'expiry_second','checkout.session.expired'),$provider);
hsp_check(vp3_hardware_store_order_row_v1($pdo,$expired['id'])['payment_status']==='expired'&&hsp_stock($pdo,$product['id'])===['on_hand'=>48,'reserved'=>0],'Verified session expiration releases the stock hold once without decrementing stock');
$provider->paid($expiredId,0);hsp_deliver($pdo,hsp_event($provider->sessions[$expiredId],'late_paid_after_release'),$provider);
$late=vp3_hardware_store_order_row_v1($pdo,$expired['id']);
hsp_check($late['payment_status']==='review_required'&&$late['fulfillment_status']==='cancelled'&&hsp_stock($pdo,$product['id'])===['on_hand'=>48,'reserved'=>0],'Late payment after release is held for review and cannot silently ship unavailable stock');

$early=hsp_order($pdo,$buyer,$product['id']);$provider->loseNextCreate=true;
hsp_reject(fn()=>vp3_hardware_store_checkout_v1($pdo,$buyer,$early['id'],1,$provider),'Lost creation response can also recover through a webhook',503);
$earlySession=$provider->keys['vp3-hardware-'.$early['id']]['id'];$provider->paid($earlySession,0);hsp_deliver($pdo,hsp_event($provider->sessions[$earlySession],'webhook_before_create_response'),$provider);
$postCount=count($provider->posts());$earlyRecovered=vp3_hardware_store_checkout_v1($pdo,$buyer,$early['id'],1,$provider);
hsp_check($earlyRecovered['order']['payment_status']==='paid'&&$earlyRecovered['checkout_url']===null&&count($provider->posts())===$postCount,'A webhook arriving before checkout persistence attaches the payment without creating another session');

$outer=hsp_order($pdo,$buyer,$product['id']);$callCount=count($provider->calls);$pdo->beginTransaction();
hsp_reject(fn()=>vp3_hardware_store_checkout_v1($pdo,$buyer,$outer['id'],1,$provider),'Uncommitted caller transactions cannot start a remote checkout');$pdo->rollBack();
hsp_check(count($provider->calls)===$callCount&&vp3_hardware_store_payment_row_v1($pdo,$outer['id'])===null,'Rejected outer transactions leave no remote attempt or uncommitted provider creation');

$originalKey=$config['billing']['stripe']['secret_key'];$config['billing']['stripe']['secret_key']='sk_test_changed_account';
hsp_reject(fn()=>vp3_hardware_store_checkout_v1($pdo,$buyer,$id,$paidView['revision'],$provider),'Changing credentials cannot resume an old account’s checkout',409);$config['billing']['stripe']['secret_key']=$originalKey;
hsp_reject(fn()=>vp3_hardware_store_checkout_url_v1('https://checkout.stripe.com.attacker.example/pay'),'Checkout redirects cannot target lookalike provider domains',503);
hsp_reject(fn()=>vp3_hardware_store_checkout_url_v1('https://attacker@checkout.stripe.com/pay'),'Checkout redirects cannot contain a username',503);

$beforeRefund=hsp_stock($pdo,$product['id']);$provider->sessions[$sessionId]['_refunded']=$provider->sessions[$sessionId]['amount_total'];
$charge=$provider->payment($sessionId)['latest_charge'];hsp_deliver($pdo,hsp_event($charge,'refund_full','charge.refunded'),$provider);
$refunded=vp3_hardware_store_order_row_v1($pdo,$id);
hsp_check($refunded['payment_status']==='refunded'&&hsp_stock($pdo,$product['id'])===$beforeRefund,'A verified full refund blocks future fulfillment without automatically restocking shipped hardware');
$refundedUnits=$pdo->prepare('SELECT * FROM vp3_hardware_owned_units_v1 WHERE order_id=?');$refundedUnits->execute([$id]);$refundedUnits=$refundedUnits->fetchAll(PDO::FETCH_ASSOC);
hsp_check(count($refundedUnits)>0&&vp3_hardware_owned_view_v1($pdo,$buyer,$refundedUnits[0])['commercial']['payment_status']==='refunded','A provider refund remains visible without erasing purchased hardware history');
hsp_reject(fn()=>hsp_request($pdo,$admin,'order_update',['id'=>$id,'expected_revision'=>(int)$refunded['revision'],'fulfillment_status'=>'completed','note'=>'','tracking_number'=>'TRACK-1','tracking_url'=>'']),'Refunded orders cannot continue fulfillment',409);
hsp_deliver($pdo,hsp_event($valid,'paid_after_refund'),$provider);
hsp_check(vp3_hardware_store_order_row_v1($pdo,$id)['payment_status']==='refunded','An old paid event cannot restore fulfillment after a current refund');

$partial=hsp_order($pdo,$buyer,$product['id']);vp3_hardware_store_checkout_v1($pdo,$buyer,$partial['id'],1,$provider);$partialSession=vp3_hardware_store_payment_row_v1($pdo,$partial['id'])['session_id'];
$provider->paid($partialSession);hsp_deliver($pdo,hsp_event($provider->sessions[$partialSession],'partial_initial_paid'),$provider);$beforePartial=hsp_stock($pdo,$product['id']);
$provider->sessions[$partialSession]['_refunded']=500;hsp_deliver($pdo,hsp_event($provider->payment($partialSession)['latest_charge'],'refund_partial','charge.refunded'),$provider);
hsp_check(vp3_hardware_store_order_row_v1($pdo,$partial['id'])['payment_status']==='review_required'&&hsp_stock($pdo,$product['id'])===$beforePartial,'A partial refund holds the order for review without fabricating a stock return');

$disputed=hsp_order($pdo,$buyer,$product['id']);vp3_hardware_store_checkout_v1($pdo,$buyer,$disputed['id'],1,$provider);$disputedSession=vp3_hardware_store_payment_row_v1($pdo,$disputed['id'])['session_id'];
$provider->paid($disputedSession);hsp_deliver($pdo,hsp_event($provider->sessions[$disputedSession],'dispute_initial_paid'),$provider);$beforeDispute=hsp_stock($pdo,$product['id']);
$provider->sessions[$disputedSession]['_disputed']=true;$payment=$provider->payment($disputedSession);
$dispute=['id'=>'dp_fixture','object'=>'dispute','payment_intent'=>$payment['id'],'charge'=>$payment['latest_charge']['id'],'amount'=>$payment['amount'],'currency'=>'usd','livemode'=>true];
hsp_deliver($pdo,hsp_event($dispute,'dispute_open','charge.dispute.created'),$provider);
hsp_check(vp3_hardware_store_order_row_v1($pdo,$disputed['id'])['payment_status']==='review_required'&&hsp_stock($pdo,$product['id'])===$beforeDispute,'A current charge dispute blocks fulfillment and preserves consumed inventory');
hsp_deliver($pdo,hsp_event($provider->sessions[$disputedSession],'paid_after_dispute'),$provider);
hsp_check(vp3_hardware_store_order_row_v1($pdo,$disputed['id'])['payment_status']==='review_required','Out-of-order payment success cannot clear a dispute review hold');

$stockBeforeCancel=hsp_stock($pdo,$product['id']);$callsBeforeCancel=count($provider->calls);
$cancelled=vp3_hardware_store_cancel_checkout_v1($pdo,$buyer,$outer['id'],1,$provider);
hsp_check($cancelled['order']['fulfillment_status']==='cancelled'&&count($provider->calls)===$callsBeforeCancel&&hsp_stock($pdo,$product['id'])['reserved']===$stockBeforeCancel['reserved']-1,'An order without a remote attempt can cancel and release its own stock locally');
$cancelPending=hsp_order($pdo,$buyer,$product['id']);$pendingOpen=vp3_hardware_store_checkout_v1($pdo,$buyer,$cancelPending['id'],1,$provider);$stockBeforeCancel=hsp_stock($pdo,$product['id']);
$provider->failNextExpiry=true;
hsp_reject(fn()=>vp3_hardware_store_cancel_checkout_v1($pdo,$buyer,$cancelPending['id'],$pendingOpen['order']['revision'],$provider),'Unconfirmed provider cancellation cannot release the reservation',409);
hsp_check(hsp_stock($pdo,$product['id'])===$stockBeforeCancel,'An open provider session keeps stock reserved after an expiry outage');
$provider->loseNextExpiry=true;$confirmedCancel=vp3_hardware_store_cancel_checkout_v1($pdo,$buyer,$cancelPending['id'],$pendingOpen['order']['revision'],$provider);
hsp_check($confirmedCancel['order']['fulfillment_status']==='cancelled'&&hsp_stock($pdo,$product['id'])['reserved']===$stockBeforeCancel['reserved']-1,'Lost expiry responses recover by retrieving the provider state before releasing inventory');
$afterCancel=hsp_stock($pdo,$product['id']);vp3_hardware_store_cancel_checkout_v1($pdo,$buyer,$cancelPending['id'],$confirmedCancel['order']['revision'],$provider);
hsp_check(hsp_stock($pdo,$product['id'])===$afterCancel,'Repeated buyer cancellation cannot release inventory twice');
$racing=hsp_order($pdo,$buyer,$product['id']);$racingOpen=vp3_hardware_store_checkout_v1($pdo,$buyer,$racing['id'],1,$provider);$racingSession=vp3_hardware_store_payment_row_v1($pdo,$racing['id'])['session_id'];
$provider->paid($racingSession);$beforeRace=hsp_stock($pdo,$product['id']);$raceResult=vp3_hardware_store_cancel_checkout_v1($pdo,$buyer,$racing['id'],$racingOpen['order']['revision'],$provider);
hsp_check($raceResult['order']['payment_status']==='paid'&&$raceResult['order']['fulfillment_status']==='processing'&&hsp_stock($pdo,$product['id'])['on_hand']===$beforeRace['on_hand']-1,'Already-completed payment wins a cancellation race and consumes its reserved stock');

// A prepacked kit is one priced, inventoried product. Canonical component facts
// belong to its frozen fulfillment record; supplier offers never do.
$boardId=hsp_id();$displayId=hsp_id();$speakerId=hsp_id();$kitId=hsp_id();
$componentBase=['kind'=>'accessory','kit_id'=>null,'description'=>'Canonical component fixture.','status'=>'published','availability'=>'quote',
    'price_cents'=>null,'stock_on_hand'=>0,'bom'=>[],'lead_time'=>'Quote separately','ready'=>false,'hardware_revision'=>'TEST-1','image_url'=>''];
$boardInput=$componentBase+['id'=>$boardId,'sku'=>'VP3-KIT-BOARD-FIXTURE','title'=>'Original controller board','details'=>[
    'manufacturer'=>'Fixture Instruments','mpn'=>'FIX-BOARD-1','hardware_catalog_ref'=>'fixture-board',
    'specs'=>[['name'=>'Supply','value'=>'5 V DC']],'sources'=>[['label'=>'Board reference','url'=>'https://docs.example.test/board']],
    'supplier_offers'=>[['supplier'=>'Private fixture purchasing','sku'=>'SUP-BOARD-1','url'=>'https://supplier.example.test/board','currency'=>'usd',
        'unit_price_cents'=>2200,'availability'=>'in_stock','stock_quantity'=>999,'checked_at'=>'2026-12-01','notes'=>'Procurement only.','evidence'=>'page']],
    'notes'=>'Original board specification.']];
$board=hsp_request($pdo,$admin,'product_save',['expected_revision'=>0,'product'=>$boardInput])['product'];
$display=hsp_request($pdo,$admin,'product_save',['expected_revision'=>0,'product'=>$componentBase+['id'=>$displayId,'sku'=>'VP3-KIT-DISPLAY-FIXTURE',
    'title'=>'Included display','details'=>['manufacturer'=>'Fixture Displays','mpn'=>'FIX-DISPLAY-1','specs'=>[['name'=>'Resolution','value'=>'800 × 480']]]]])['product'];
$speaker=hsp_request($pdo,$admin,'product_save',['expected_revision'=>0,'product'=>$componentBase+['id'=>$speakerId,'sku'=>'VP3-KIT-SPEAKER-FIXTURE',
    'title'=>'Fixture speaker','details'=>['manufacturer'=>'Fixture Audio','mpn'=>'FIX-SPEAKER-1']]] )['product'];
$kit=hsp_request($pdo,$admin,'product_save',['expected_revision'=>0,'product'=>['id'=>$kitId,'sku'=>'VP3-PREPACKED-KIT-FIXTURE','kind'=>'kit','kit_id'=>'screen-camera-starter-v1',
    'title'=>'Canonical screen kit','description'=>'One prepacked kit, including board display and two speakers.','status'=>'published','availability'=>'in_stock',
    'price_cents'=>12900,'stock_on_hand'=>5,'bom'=>[],'lead_time'=>'Fixture stock','ready'=>true,'hardware_revision'=>'KIT-1','image_url'=>'',
    'details'=>['manufacturer'=>'VP3 Fixture','mpn'=>'FIX-KIT-1'],
    'kit_items'=>[['product_id'=>$boardId,'quantity'=>1,'included_with_product_id'=>null],['product_id'=>$displayId,'quantity'=>1,'included_with_product_id'=>$boardId],
        ['product_id'=>$speakerId,'quantity'=>2,'included_with_product_id'=>null]]]])['product'];
$kitOrder=hsp_order($pdo,$buyer,$kitId,2);$kitSnapshotJson=$kitOrder['snapshot_json'];$kitSnapshot=json_decode($kitSnapshotJson,true,32,JSON_THROW_ON_ERROR);
$kitLine=$kitSnapshot['items'][0];$frozenParts=array_column($kitLine['kit_contents'],null,'product_id');
hsp_check(count($kitSnapshot['items'])===1&&$kitLine['inventory_policy']==='prepacked_kit'&&$kitLine['line_total_cents']===25800,
    'Two kits remain one retail order line without billing their included components again');
hsp_check((bool)preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D',$kitLine['order_line_id'])&&count($frozenParts)===3,
    'A kit order line has a stable identity and a complete canonical component snapshot');
hsp_check($frozenParts[$boardId]['product_revision']===$board['revision']&&$frozenParts[$boardId]['manufacturer']==='Fixture Instruments'
    &&$frozenParts[$boardId]['mpn']==='FIX-BOARD-1'&&$frozenParts[$boardId]['specs'][0]['value']==='5 V DC',
    'The purchased board retains its catalog identity revision manufacturer MPN and specification');
hsp_check($frozenParts[$speakerId]['quantity_per_kit']===2&&$frozenParts[$speakerId]['quantity_total']===4
    &&$frozenParts[$displayId]['included_with_product_id']===$boardId&&$frozenParts[$displayId]['quantity_total']===2,
    'Kit quantities scale with the purchase and preserve the included-with parent relationship');
hsp_check(!str_contains($kitSnapshotJson,'supplier_offers')&&!str_contains($kitSnapshotJson,'Private fixture purchasing')&&!str_contains($kitSnapshotJson,'SUP-BOARD-1'),
    'Private supplier prices and stock references never enter a buyer order snapshot');
hsp_check(hsp_stock($pdo,$kitId)===['on_hand'=>5,'reserved'=>2]&&hsp_stock($pdo,$boardId)===['on_hand'=>0,'reserved'=>0]
    &&hsp_stock($pdo,$displayId)===['on_hand'=>0,'reserved'=>0]&&hsp_stock($pdo,$speakerId)===['on_hand'=>0,'reserved'=>0],
    'Kit checkout reserves prepacked kit stock without allocating component or supplier inventory');
vp3_hardware_store_checkout_v1($pdo,$buyer,$kitOrder['id'],1,$provider);$kitSession=vp3_hardware_store_payment_row_v1($pdo,$kitOrder['id'])['session_id'];
$kitRequest=$provider->keys['vp3-hardware-'.$kitOrder['id']]['params'];
hsp_check(count($kitRequest['line_items'])===1&&$kitRequest['line_items'][0]['quantity']===2&&$kitRequest['line_items'][0]['price_data']['unit_amount']===12900
    &&$kitRequest['metadata']['vp3_snapshot_sha256']===hash('sha256',$kitSnapshotJson),
    'The provider charges the kit once and binds payment to the full frozen component snapshot');
$boardInput['title']='Changed controller board';$boardInput['details']['manufacturer']='Changed manufacturer';$boardInput['details']['mpn']='FIX-BOARD-2';
$boardInput['details']['specs'][0]['value']='12 V DC';$boardInput['details']['supplier_offers'][0]['unit_price_cents']=9900;
$changedBoard=hsp_request($pdo,$admin,'product_save',['expected_revision'=>$board['revision'],'product'=>$boardInput])['product'];
hsp_check($changedBoard['revision']===$board['revision']+1&&$changedBoard['details']['mpn']==='FIX-BOARD-2',
    'A real later catalog edit changes the current component rather than the purchased record');
$provider->paid($kitSession,2064);$kitPaidEvent=hsp_event($provider->sessions[$kitSession],'canonical_kit_paid');hsp_deliver($pdo,$kitPaidEvent,$provider);
$kitPaid=vp3_hardware_store_order_row_v1($pdo,$kitOrder['id']);$buyerKit=hsp_request($pdo,$buyer,'order_get',['id'=>$kitOrder['id']])['order'];
hsp_check($kitPaid['payment_status']==='paid'&&$kitPaid['snapshot_json']===$kitSnapshotJson&&$buyerKit['snapshot']['items'][0]===$kitLine,
    'Verified payment after component edits preserves the complete purchased kit snapshot');
hsp_check(hsp_stock($pdo,$kitId)===['on_hand'=>3,'reserved'=>0]&&hsp_stock($pdo,$boardId)===['on_hand'=>0,'reserved'=>0]
    &&hsp_stock($pdo,$speakerId)===['on_hand'=>0,'reserved'=>0],
    'A paid prepacked kit consumes only the kit SKU inventory');
$kitDuplicate=hsp_deliver($pdo,$kitPaidEvent,$provider);
hsp_check(($kitDuplicate['duplicate']??false)&&hsp_stock($pdo,$kitId)===['on_hand'=>3,'reserved'=>0],
    'Duplicate signed kit payment delivery cannot consume the kit or its components again');
$ownedKits=$pdo->prepare('SELECT * FROM vp3_hardware_owned_units_v1 WHERE order_id=? ORDER BY unit_ordinal');$ownedKits->execute([$kitOrder['id']]);$ownedKits=$ownedKits->fetchAll(PDO::FETCH_ASSOC);
hsp_check(count($ownedKits)===2&&$ownedKits[0]['id']!==$ownedKits[1]['id']&&(int)$ownedKits[0]['unit_ordinal']===1&&(int)$ownedKits[1]['unit_ordinal']===2,'The actual verified-payment hook registers two independent kits exactly once');
hsp_check(json_decode($ownedKits[0]['snapshot_json'],true,40,JSON_THROW_ON_ERROR)===$kitLine&&json_decode($ownedKits[1]['snapshot_json'],true,40,JSON_THROW_ON_ERROR)===$kitLine,'Both paid kit instances retain the exact frozen component and Builder purchase snapshot');
$lateUnits=$pdo->prepare('SELECT COUNT(*) FROM vp3_hardware_owned_units_v1 WHERE order_id=?');$lateUnits->execute([$expired['id']]);
hsp_check((int)$lateUnits->fetchColumn()===0,'A late payment awaiting commercial review cannot create purchase-backed installed hardware');
require __DIR__.'/hardware-store-specialist-v1.php';
require __DIR__.'/hardware-store-operations-v6.php';
require __DIR__.'/hardware-store-readiness-v1.php';
echo 'Hardware Store Payments: '.$checks.' checks passed ('.($dsn?'MySQL':'SQLite').").\n";
