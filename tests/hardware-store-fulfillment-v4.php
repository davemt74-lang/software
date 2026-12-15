<?php
declare(strict_types=1);
/** Continue the Phase 3 pilot through signed test checkout, delivery, repair and replacement. */
(static function(PDO $pdo,array $admin,array $buyer,string $product){
    $before=$GLOBALS['checks'];
    vp3_hardware_owned_install_v1($pdo);
    vp3_hardware_store_payment_install_v1($pdo);
    $other=['id'=>3,'role'=>'user'];
    $stock=static fn()=>hsp_stock($pdo,$product)['on_hand'];
    $insights=static fn()=>array_column(hs_call($admin,'hardware_insights')['products'],null,'id')[$product];
    $initial=$insights();
    hs_check($initial['free']===9&&$initial['run_cost']===69500&&$initial['sold']===0,'Nine available, recorded costs and no sales');
    $row=hsp_order($pdo,$buyer,$product,2);
    $id=$row['id'];
    $get=static fn()=>hs_call($admin,'dispatch_get',['id'=>$id]);
    $provider=new HardwareStripeFixtureV1($pdo);
    hs_check($insights()['reserved']===2&&$insights()['free']===7,'Holds reduce available inventory');
    hs_denied(409,$get,'No packing unpaid orders');
    vp3_hardware_store_checkout_v1($pdo,$buyer,$id,1,$provider);
    $sid=vp3_hardware_store_payment_row_v1($pdo,$id)['session_id'];
    $provider->paid($sid);
    $event=hsp_event($provider->sessions[$sid],'pilot_mat_paid');
    hsp_deliver($pdo,$event,$provider);hsp_deliver($pdo,$event,$provider);
    $state=$get();
    hs_check($stock()===7&&count($state['units'])===2&&$state['order']['payment_status']==='paid','Verified payment replay consumes stock once');
    hs_check($insights()['unassigned']===2,'Two units need assignment');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'&&PHP_SAPI==='cli'&&getenv('VP3_DISPATCH_TEST_DB')){
        $db=(string)getenv('VP3_DISPATCH_TEST_DB');
        if(is_file($db))throw new RuntimeException('Use a new test database.');
        $pdo->exec('VACUUM INTO '.$pdo->quote($db));
        file_put_contents($db.'.order',$id);
    }
    $units=$state['units'];
    $owner=static fn($i,$who=null)=>vp3_hardware_owned_request_v1($pdo,$who??$buyer,
        ['action'=>'get','owner_id'=>($who??$buyer)['id'],'id'=>$units[$i]['unit_id']])['item'];
    $change=static function($i,$op,$detail=[],$who=null)use($pdo,$get,$id,$admin,$buyer){
        $page=$get();$item=$page['units'][$i];$data=$detail+['id'=>$id,'unit_id'=>$item['unit_id'],'op'=>$op,
            'label_id'=>$item['record']['id']??null,'revision'=>$page['order']['revision']];
        if(in_array($op,['register','setup','claim'],true)){
            $who??=$buyer;
            return vp3_hardware_owned_request_v1($pdo,$who,['action'=>'unit_service','owner_id'=>$who['id']]+$data);
        }
        return hs_call($who??$admin,'dispatch_change',$data);
    };
    $step=static fn($status,$tracking='')=>hs_call($admin,'order_update',['id'=>$id,'expected_revision'=>$get()['order']['revision'],
        'fulfillment_status'=>$status,'tracking_number'=>$tracking,'note'=>'Fixture order']);
    $pick=['serial'=>'MAT-1'];$packed=['days'=>365];$confirm=['confirmed'=>true];
    $otherPick=['serial'=>'mat-2'];
    hs_denied(403,fn()=>hs_call($buyer,'hardware_insights'),'No buyer insights');
    hs_denied(403,fn()=>hs_call($buyer,'serial_stock',['product_id'=>$product]),'No buyer inventory');
    hs_denied(403,fn()=>hs_call($buyer,'dispatch_get',['id'=>$id]),'Private packing');
    hs_denied(403,fn()=>$change(0,'pick',$pick,$buyer),'No buyer packing');
    hs_denied(404,fn()=>$owner(0,$other),'Other account cannot read unit');
    hs_denied(409,fn()=>$step('shipped','TEST'),'Order API cannot bypass packing');
    hs_denied(409,fn()=>$change(0,'pick',['serial'=>'MAT-10']),'Scrap cannot ship');
    hs_denied(409,fn()=>$change(0,'pick',['serial'=>'UNKNOWN']),'Unreleased serial blocked');
    hs_denied(404,fn()=>$change(0,'pick',['unit_id'=>hs_id(1)]+$pick),'Unknown purchased unit denied');
    $change(0,'pick',$pick);
    hs_check($owner(0)['dispatch']===null,'Hide unshipped serials from buyers');
    hs_denied(409,fn()=>$change(1,'pick',$pick),'Serial cannot serve two units');
    hs_denied(409,fn()=>$change(1,'pick',['revision'=>$state['order']['revision']]+$otherPick),'Stale packing blocked');
    hs_denied(409,fn()=>$change(0,'pack',$otherPick+$packed),'Second scan must match');
    hs_denied(0,fn()=>$change(0,'pack',['days'=>-1]+$pick),'Bound warranty');
    $change(0,'unpick');$change(0,'pick',$pick);
    $change(0,'pack',$pick+$packed);
    hs_denied(409,fn()=>$step('ready'),'Partial package rejected');
    $change(1,'pick',$otherPick);
    $change(1,'pack',$otherPick+['days'=>0]);
    $step('ready');
    $change(1,'unpick');
    hs_check($get()['order']['fulfillment_status']==='processing'&&$stock()===7,'Correct a packing error before shipment without stock drift');
    $change(1,'pick',$otherPick);
    $change(1,'pack',$otherPick+['days'=>0]);
    $step('ready');
    hs_denied(409,fn()=>$step('completed'),'No skipped tracking');
    hs_denied(0,fn()=>$step('shipped'),'Actual tracking required');
    $step('shipped','TRACK-MAT');
    $a=$owner(0)['dispatch'];$b=$owner(1)['dispatch'];
    hs_check($stock()===7&&$a['serial']==='MAT-1'&&$b['serial']==='MAT-2','Shipped separate serials without another stock deduction');
    hs_check($a['tracking_number']==='TRACK-MAT'&&$a['warranty_until']-$a['shipped_at']===365*86400&&$b['warranty_until']===null,'Warranty calculation and manual review');
    hs_check(!str_contains(json_encode($a),'Private fixture')&&!isset($a['batch_id'])&&!isset($a['producer_id']),'Buyer sees no batch, supplier or producer');
    hs_denied(409,fn()=>$change(0,'unpick'),'Cannot reassign shipped serial');
    hs_denied(404,fn()=>$change(0,'register',$pick+$confirm,$other),'QR is no ownership credential');
    hs_denied(409,fn()=>$change(0,'register',$otherPick+$confirm),'Wrong physical serial rejected');
    hs_denied(409,fn()=>$change(0,'register',$pick),'Confirmation required');
    hs_denied(409,fn()=>$change(0,'register',['label_id'=>$b['id']]+$pick+$confirm),'Label bound to unit');
    $change(0,'register',$pick+$confirm);
    hs_check($owner(0)['setup']['receipt_status']==='received'&&$owner(1)['setup']['receipt_status']==='awaiting_delivery','Delivery is per serial');
    hs_denied(409,fn()=>$change(0,'register',$pick+$confirm),'Already registered');
    $step('completed');
    hs_check($owner(1)['dispatch']['stage']==='delivered'&&!$owner(1)['dispatch']['registered_at'],'Delivery is separate from owner registration');
    $change(1,'register',$otherPick+$confirm);
    $originalDevice=require __DIR__.'/hardware-device-products-v5.php';
    $provider->sessions[$sid]['_refunded']=500;
    hsp_deliver($pdo,hsp_event($provider->payment($sid)['latest_charge'],'two_devices_credit','charge.refunded'),$provider);
    $service=new Vp3DeviceServiceV1($pdo);
    foreach([$a,$b] as $i=>$label){
        $status=$service->owner($buyer,(object)['owner_id'=>$buyer['id'],'action'=>'product_status','unit_id'=>$units[$i]['unit_id'],'label_id'=>$label['id']]);
        hs_check(isset($status['profile']),'A partial credit retains access to registered device '.($i+1));
    }
    vp3_store_money_v6($pdo,$admin,'credit_review',['id'=>$id,'credit'=>500,'confirmed'=>true,
        'reason'=>'Verified price adjustment','expected_revision'=>(int)vp3_hardware_store_order_row_v1($pdo,$id)['revision']],$provider);
    hs_check(vp3_hardware_store_order_row_v1($pdo,$id)['payment_status']==='paid','Review restores ordinary order operations');
    $change(0,'setup',['setup'=>'installed']+$confirm);
    hs_check($owner(0)['setup']['installation_status']==='installed','Guided setup stored');
    $note=['note'=>'Housing issue'];
    $change(0,'claim',$note);
    hs_check($insights()['cases']===1&&$owner(0)['dispatch']['claim_id'],'Open claim surfaced');
    hs_check($insights()['service_orders']===[['order'=>$id,'serial'=>'MAT-1','status'=>'requested']],'Specialist report links the open case to the sale');
    $pdo->exec("UPDATE users SET role='user' WHERE id=1");
    hs_denied(403,fn()=>hs_call($admin,'hardware_insights'),'Recheck admin privileges');
    $pdo->exec("UPDATE users SET role='admin' WHERE id=1");
    hs_denied(409,fn()=>$change(0,'claim',$note),'Duplicate case rejected');
    hs_denied(409,fn()=>$change(0,'receive_return',$note),'Requires authorization');
    $change(0,'authorize',$note);
    $revoked=vp3_dispatch_rows_v4($pdo,'SELECT * FROM vp3_connected_devices_v1 WHERE id=?',[$originalDevice])[0];
    hs_check($revoked['state']==='revoked'&&!$revoked['credential_hash']&&!$revoked['session_hash']&&!$revoked['active_unit_id'],'A return severs the previous installation');

    $swap=['serial'=>'MAT-3','tracking'=>'REPLACEMENT-3']+$note+$confirm;
    hs_denied(409,fn()=>$change(0,'replace',$swap),'Wait for returned hardware');
    $change(0,'receive_return',$note);
    hs_denied(409,fn()=>$change(0,'replace',['serial'=>'MAT-2']+$swap),'No replacement with allocated device');
    $pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_reserved=stock_on_hand WHERE id=?')->execute([$product]);
    hs_denied(409,fn()=>$change(0,'replace',$swap),'Protect other reservations');
    $pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_reserved=0 WHERE id=?')->execute([$product]);
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $pdo->exec($mysql?"CREATE TRIGGER reject_replacement_v4 BEFORE INSERT ON vp3_hardware_dispatch_v4 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Replacement fixture failure'"
        :"CREATE TRIGGER reject_replacement_v4 BEFORE INSERT ON vp3_hardware_dispatch_v4 BEGIN SELECT RAISE(ABORT,'Replacement fixture failure'); END");
    try{$change(0,'replace',$swap);throw new RuntimeException('Expected replacement transaction failure');}
    catch(PDOException $e){hs_check(str_contains($e->getMessage(),'Replacement fixture failure'),'Injected failure reached replacement insert');}
    finally{$pdo->exec('DROP TRIGGER reject_replacement_v4');}
    hs_check($stock()===7&&$owner(0)['dispatch']['id']===$a['id']&&$owner(0)['dispatch']['service']==='returned'
        &&$owner(0)['setup']['installation_status']==='installed','Failed replacement rolls back stock, original label and owner setup');
    $change(0,'replace',$swap);
    $new=$owner(0)['dispatch'];
    hs_check($new['serial']==='MAT-3'&&$new['tracking_number']==='REPLACEMENT-3'&&$new['warranty_until']===$a['warranty_until'],'Retain original coverage with separate tracking');
    hs_check(!$new['registered_at']&&$owner(0)['setup']['installation_status']==='not_started'&&$stock()===6,'Reset replacement setup and consume exactly one spare');
    hs_denied(409,fn()=>$change(0,'register',['label_id'=>$a['id'],'serial'=>'MAT-3']+$confirm),'Retired QR blocked');
    hs_denied(409,fn()=>$change(0,'replace',$swap),'No duplicate replacement');
    $change(0,'register',['serial'=>'MAT-3']+$confirm);
    $replacementView=(new Vp3DeviceServiceV1($pdo))->owner($buyer,(object)['owner_id'=>$buyer['id'],'action'=>'product_status','unit_id'=>$units[0]['unit_id'],'label_id'=>$new['id']]);
    hs_check(!$replacementView['device']&&!$replacementView['profile']['parts']&&!$replacementView['profile']['alerts'],'Replacements do not inherit an active profile or alert route');
    hs_check(in_array('MAT-1',array_column($replacementView['history'],'serial'),true),'Prior serial retained in unit history');
    $change(1,'claim',$note);
    $change(1,'authorize',$note);
    $change(1,'receive_return',$note);
    $change(1,'repair',$note);
    $change(1,'reship',['tracking'=>'RETURN-2']+$note+$confirm);
    hs_check($owner(1)['dispatch']['serial']==='MAT-2'&&$owner(1)['dispatch']['tracking_number']==='RETURN-2'&&$stock()===6,'Repair reuses original unit');
    $change(1,'register',$otherPick+$confirm);
    $change(1,'claim',$note);$change(1,'decline',['note'=>'Outside coverage']);
    hs_check(count($owner(1)['dispatch']['history'])>=9&&$insights()['cases']===0,'Closed case history retained');
    $stats=$insights();
    hs_check($stats['gross']===29800&&$stats['sold']===2&&$stats['replaced']===1&&$stats['cost']===23169,'Matched sales and three rounded unit costs');
    hs_check($stats['fees']===924&&$stats['profit']===5207&&$stats['margin']===17.8&&$stats['credits']===500&&$stats['net']===29300,'Approved $5 credit reduces profit exactly once after replacement');
    require __DIR__.'/hardware-store-sales-v7.php';
    $limits=['product_id'=>$product,'minimum'=>6,'target'=>10,'revision'=>0];
    hs_denied(403,fn()=>hs_call($buyer,'reorder_set',$limits),'No customer thresholds');
    hs_call($admin,'reorder_set',$limits);
    hs_check($insights()['reorder']===4&&$stock()===6,'Four recommended without purchase');
    hs_denied(409,fn()=>hs_call($admin,'reorder_set',$limits),'Stale threshold');
    $history=hs_call($admin,'serial_stock',['product_id'=>$product,'serial'=>'mat-1']);
    hs_check(count($history['rows'])===1&&$history['rows'][0]['service']==='replaced'&&$history['rows'][0]['order_id']===$id,'Trace former serial to sale');
    vp3_hardware_store_install_v1($pdo);
    hs_check($insights()['reorder']===4&&$owner(0)['dispatch']['registered_at'],'Upgrade retains service data');
    $change(1,'claim',$note);$change(1,'authorize',$note);$change(1,'receive_return',$note);
    $change(1,'retire',$note+$confirm);
    hs_check($owner(1)['dispatch']['service']==='retired'&&$stock()===6,'Final return quarantined without automatic restock');
    hs_denied(409,fn()=>$change(1,'claim',$note),'Retired item cannot be resubmitted');

    $provider->sessions[$sid]['_refunded']=$provider->sessions[$sid]['amount_total'];
    hsp_deliver($pdo,hsp_event($provider->sessions[$sid],'pilot_refund'),$provider);
    hs_check($insights()['excluded']===3&&$insights()['gross']===0&&$stock()===6,'Reversal flags entries without inventing new stock');
    $reversed=hs_call($admin,'sales_report',['mode'=>'test','product'=>$product])['report']['current'];
    hs_check($reversed['revenue']===0&&$reversed['reversed']===2&&$reversed['profit']===-$reversed['expenses']&&$reversed['goods']===23169,'Verified full reversal retains all production costs');
    hs_denied(409,$get,'Reversed order blocked');
    echo 'HARDWARE_FULFILLMENT_V4=PASS checks='.($GLOBALS['checks']-$before).PHP_EOL;
})($pdo,$admin,$buyer,$product);
