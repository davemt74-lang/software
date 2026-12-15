<?php
declare(strict_types=1);

// Run on both database engines with the checkout and signed webhook suite.
(static function()use($pdo,$admin,$buyer,$other){
    global $config;
    $key=&$config['billing']['stripe']['secret_key'];$original=$key;
    $fake=new HardwareStripeFixtureV1($pdo);
    $item=hsp_request($pdo,$admin,'product_save',['expected_revision'=>0,'product'=>['id'=>hsp_id(),'sku'=>'TEST-ISOLATION','kind'=>'accessory','kit_id'=>'',
        'title'=>'Checkout isolation fixture','description'=>'Simulated item','status'=>'published','availability'=>'in_stock',
        'price_cents'=>4995,'stock_on_hand'=>50,'bom'=>[],'lead_time'=>'','ready'=>true]])['product'];
    $sku=$item['id'];$stock=static fn()=>vp3_hardware_store_product_row_v1($pdo,$sku);
    $baseline=$stock();$run=static fn()=>hsp_request($pdo,$admin,'store_readiness')['readiness'];
    $view=static fn($id)=>hsp_request($pdo,$other,'order_get',['id'=>$id])['order'];
    $counts=static fn()=>array_map(static fn($table)=>(int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn(),
        ['vp3_hardware_store_orders_v1','vp3_hardware_store_events_v1','vp3_hardware_store_payments_v1','vp3_hardware_store_webhooks_v1',
         'vp3_store_packages_v6','vp3_hardware_store_carts_v1','vp3_hardware_owned_units_v1','vp3_hardware_notices_v6']);
    hsp_reject(fn()=>hsp_request($pdo,$buyer,'store_readiness'),'Buyer cannot read launch report',403);
    hsp_reject(fn()=>hsp_request($pdo,$admin,'store_readiness',['live'=>true]),'No client-selected live mode');
    $before=$counts();$report=$run();$again=$run();
    hsp_check($before===$counts()&&$stock()===$baseline&&!$fake->calls,'Rerun has no transaction, customer or inventory side effects');
    hsp_check($report['health']['mode']==='live'&&$report['health']['fresh'],'Live callback evidence scoped to the active mock key');
    $listing=array_column($report['listings'],null,'id')[$sku];
    hsp_check($listing['kind']==='accessory'&&$listing['blocking']&&in_array('Add product photo',$listing['needs'],true),'Components included with actionable photo fix');
    hsp_check((bool)$report['rehearsals']&&!$report['public'],'Local rehearsal when public store closed');
    $encoded=json_encode($report);
    foreach([$key,'whsec_','buyer@example.test','credential_sha256','shipping_json'] as $private)
        hsp_check(!str_contains($encoded,$private),'Readiness excludes credentials and customer details');
    $key='';hsp_check(!$run()['health']['configured'],'Missing credentials reported');
    $key='sk_test_hardware_unit';$empty=$run();
    $seen=(int)$pdo->query('SELECT MAX(event_sequence) FROM vp3_hardware_store_events_v1')->fetchColumn();
    hsp_check(!$empty['health']['webhook_at']&&!$empty['health']['payment_at'],'Never reuse live receipts for test');
    $test=hsp_order($pdo,$other,$sku,2);$id=$test['id'];
    hsp_check($test['kind']==='test'&&!$test['stock_reserved']&&$stock()===$baseline,'50 available and zero reserved at test preparation');
    $key=$original;
    hsp_reject(fn()=>vp3_hardware_store_checkout_v1($pdo,$other,$id,1,$fake),'Mode change before payment refused',409);
    $key='sk_test_hardware_unit';
    vp3_hardware_store_checkout_v1($pdo,$other,$id,1,$fake);
    $attempt=vp3_hardware_store_payment_row_v1($pdo,$id);$sid=$attempt['session_id'];
    hsp_check(!(bool)$attempt['livemode']&&$stock()===$baseline,'Starting test payment does not reserve inventory');
    $fake->paid($sid);$webhook=hsp_event($fake->sessions[$sid],'isolation');
    hsp_deliver($pdo,$webhook,$fake);
    hsp_check(!empty(hsp_deliver($pdo,$webhook,$fake)['duplicate']),'Duplicate test webhook acknowledged once');
    $paid=$view($id);
    hsp_check(vp3_store_attention_v6($pdo,(int)$other['id'],['offer'=>$seen,'order'=>$seen])===null,'A test receipt does not queue a customer notice');
    hsp_check($paid['test']&&$paid['payment_status']==='paid'&&$paid['fulfillment_status']==='test_complete'&&$stock()===$baseline,
        'Test payment keeps 50 stock, zero reserved and same revision');
    hsp_check(!isset($paid['confirmation'])&&!isset($paid['pieces']),'No shipment or purchase receipt for test');
    hsp_check(!vp3_hardware_owned_register_order_v1($pdo,$id)&&!in_array($id,vp3_hardware_owned_pending_orders_v1($pdo,(int)$other['id'],10),true),'Test creates no owned device');
    hsp_check(!in_array($id,array_column(hsp_request($pdo,$admin,'orders')['orders'],'id'),true)
        &&!in_array($id,array_column(hsp_request($pdo,$other,'orders')['orders'],'id'),true),'Test excluded from default histories');
    $lookup=static fn($who)=>hsp_request($pdo,$who,'order_page',['tests'=>true,'search'=>$id])['orders'];
    hsp_check(count($lookup($other))===1&&!$lookup($buyer),'Owner-only test history');
    hsp_reject(fn()=>hsp_request($pdo,$admin,'order_update',['id'=>$id,'expected_revision'=>$paid['revision'],'fulfillment_status'=>'ready']),'No fulfillment',409);
    hsp_reject(fn()=>hsp_request($pdo,$admin,'dispatch_get',['id'=>$id]),'No device dispatch');
    $verified=$run();
    hsp_check($verified['test_receipt']&&$verified['health']['fresh']&&$verified['health']['mode']==='test'&&$verified['blockers'],'Test receipt and webhook proof never certify live launch');
    $pdo->prepare("UPDATE vp3_hardware_store_webhooks_v1 SET created_at=? WHERE order_id=?")->execute([time()-31*86400,$id]);
    hsp_check(!$run()['health']['fresh'],'Stale webhook history flagged');
    $cancel=hsp_order($pdo,$other,$sku);vp3_hardware_store_cancel_checkout_v1($pdo,$other,$cancel['id'],1,$fake);
    hsp_check($view($cancel['id'])['fulfillment_status']==='cancelled'&&$stock()===$baseline,'Cancel a test without a stock release');
    $expire=hsp_order($pdo,$other,$sku);$pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET hold_expires_at=? WHERE id=?')->execute([time()-5,$expire['id']]);
    hsp_check(vp3_store_reservations_v1($pdo,$fake)[$expire['id']]==='released'&&$stock()===$baseline,'Expired tests never affect stock');
    $cart=vp3_hardware_store_cart_v1($pdo,(int)$other['id']);
    $quote=hsp_request($pdo,$other,'quote_request',['email'=>'test@example.test','cart_revision'=>$cart['revision'],'request_id'=>hsp_id(),'shipping'=>hsp_shipping()])['order'];
    hsp_request($pdo,$admin,'order_update',['id'=>$quote['id'],'expected_revision'=>1,'fulfillment_status'=>'reviewing','note'=>'Review test service']);
    $offer=hsp_request($pdo,$admin,'quote_offer',['id'=>$quote['id'],'expected_revision'=>2,'service_cents'=>25,'description'=>'Test service','days'=>1])['order']['offer'];
    $accept=static fn()=>hsp_request($pdo,$other,'quote_accept',['id'=>$quote['id'],'offer_hash'=>$offer['hash'],'expected_revision'=>3,
        'terms_accepted'=>true,'shipping'=>hsp_shipping()])['order'];
    $q=$accept();
    hsp_check($q['test']&&$accept()['id']===$q['id']&&$view($quote['id'])['fulfillment_status']==='quoted'&&$stock()===$baseline,'Test offer leaves active quote and stock untouched');
    hsp_check(vp3_store_attention_v6($pdo,(int)$other['id'],['offer'=>$seen,'order'=>$seen])===null,'No customer notification for a sandbox offer');
    // Emulate an unpaid, pre-upgrade test hold using its original snapshot schema.
    $legacy=hsp_order($pdo,$other,$sku,3);$oldId=$legacy['id'];
    $snapshot=json_decode($legacy['snapshot_json'],true);unset($snapshot['checkout_kind']);
    vp3_hardware_store_checkout_v1($pdo,$other,$oldId,1,$fake);
    $pending=vp3_hardware_store_payment_row_v1($pdo,$oldId);$oldSid=$pending['session_id'];
    $frozen=vp3_hardware_store_json_v1($snapshot);
    $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET kind='purchase',stock_reserved=1,snapshot_json=? WHERE id=?")->execute([$frozen,$oldId]);
    $pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_reserved=3 WHERE id=?')->execute([$sku]);
    $fake->sessions[$oldSid]['metadata']['vp3_snapshot_sha256']=hash('sha256',$frozen);
    $fake->paid($oldSid);hsp_deliver($pdo,hsp_event($fake->sessions[$oldSid],'old_hold'),$fake);
    hsp_check($view($oldId)['test']&&hsp_stock($pdo,$sku)===['on_hand'=>50,'reserved'=>0],'Legacy checkout releases the old hold without consuming stock');
    $pdo->beginTransaction();
    try{
        $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET kind='purchase' WHERE id=?")->execute([$oldId]);
        $historic=$run();
        hsp_check($historic['health']['historic_tests']===1&&$view($oldId)['test'],'Historic sales flagged for manual reconciliation');
        hsp_check(count(hsp_request($pdo,$other,'order_page',['search'=>$oldId])['orders'])===0,'Historical tests excluded from ordinary sales');
        hsp_check(!vp3_hardware_owned_register_order_v1($pdo,$oldId),'Legacy sandbox receipts do not backfill devices');
    }finally{$pdo->rollBack();}
    $key=$original;
    hsp_reject($accept,'Switch to live requires new offer',409);
    $sale=hsp_order($pdo,$other,$sku,2);
    hsp_check(hsp_stock($pdo,$sku)===['on_hand'=>50,'reserved'=>2],'Live-mode fixture still reserves');
    vp3_hardware_store_checkout_v1($pdo,$other,$sale['id'],1,$fake);
    $live=vp3_hardware_store_payment_row_v1($pdo,$sale['id'])['session_id'];$fake->paid($live);
    $event=hsp_event($fake->sessions[$live],'isolated_live');
    hsp_deliver($pdo,$event,$fake);hsp_deliver($pdo,$event,$fake);
    hsp_check(hsp_stock($pdo,$sku)===['on_hand'=>48,'reserved'=>0],'Live-mode fixture consumes once');
    $pdo->prepare("UPDATE vp3_hardware_store_products_v1 SET image_url='https://example.test/product.jpg',revision=revision+1 WHERE id=?")->execute([$sku]);
    $updated=array_column($run()['listings'],null,'id')[$sku];
    hsp_check(!$updated['blocking']&&!$updated['needs']&&$updated['stock']===48,'Retest picks up a listing fix and new stock');
    echo "STORE_READINESS=PASS test=50→50 live_fixture=50→48\n";
})();
