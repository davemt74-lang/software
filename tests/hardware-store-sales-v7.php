<?php
declare(strict_types=1);

// Runs against the same provider-verified, two-device sale with one warranty replacement.
(static function()use($pdo,$admin,$buyer,$id,$product):void{
    $before=$GLOBALS['checks'];
    $query=['mode'=>'live','product'=>$product];
    $read=static fn($filters=[])=>hs_call($admin,'sales_report',$filters+$query)['report'];
    hs_denied(403,fn()=>hs_call($buyer,'sales_report',$query),'Only administrators can see profit');
    hs_denied(403,fn()=>hs_call($buyer,'sales_costs',['id'=>$id]),'Buyer cannot view private costs');
    hs_denied(0,fn()=>$read(['days'=>28]),'Reject arbitrary periods');
    $report=$read();$entry=$report['products'][0];$now=$report['current'];
    hs_check($now['orders']===1&&$now['units']===2&&$now['sold']===2&&$now['replaced']===1,'Multiple serials count once per order');
    hs_check($now['profit']===5207&&$now['net']===29300&&$now['margin']===17.8&&$now['estimated']===1,'Dashboard includes the approved credit');
    hs_check($now['profit']===$now['revenue']-$now['expenses']&&$now['goods']===23169,'Revenue and expenses reconcile');
    hs_check($read(['mode'=>'test'])['current']['orders']===0,'No live sales in test results');
    foreach([7,30,90,365] as $period){
        $trend=$read(['days'=>$period]);
        hs_check(array_sum(array_column($trend['series'],'profit'))===5207&&$trend['previous']['orders']===0,'Trend reconciles for '.$period.' days');
    }
    $row=vp3_hardware_store_order_row_v1($pdo,$id);$row['expense']=null;$row['dispute_status']='';
    $dispatch=[];
    foreach(vp3_dispatch_rows_v4($pdo,'SELECT * FROM vp3_hardware_dispatch_v4 WHERE order_id=? AND shipped_at IS NOT NULL',[$id]) as $part)$dispatch[$part['unit_id']][]=$part;
    $lots=vp3_store_batches_v7($pdo,$admin['id']);
    foreach([0=>5707,500=>5207,2500=>3207] as $credit=>$expected){
        $row['refunded_cents']=$credit;
        $project=vp3_store_sale_v7($row,$dispatch,[],[],$lots)[$product];
        hs_check($project['profit']===$expected,'Two-device profit at '.$credit.' cents of credits');
    }
    $row['dispute_status']='open';
    hs_check(vp3_store_finish_metrics_v7(vp3_store_sale_v7($row,$dispatch,[],[],$lots)[$product])['profit']===null,'Open dispute is not a profit');
    $row['dispute_status']='lost';
    $lost=vp3_store_sale_v7($row,$dispatch,[],[],$lots)[$product];
    hs_check($lost['profit']===-24093-$row['shipping_cents']&&$lost['sold']===0&&$lost['reversed']===2,'Loss keeps costs on every shipped unit');
    $row['dispute_status']='won';
    hs_check(vp3_store_sale_v7($row,$dispatch,[],[],$lots)[$product]['profit']===3207,'Dispute win restores only net revenue');
    $costs=hs_call($admin,'sales_costs',['id'=>$id])['record'];
    $expense=['id'=>$id,'revision'=>0,'source_revision'=>$costs['source_revision'],'values'=>['fees'=>400,'postage'=>$row['shipping_cents']+100,'labor'=>50,'packaging'=>23,'service'=>1]+$costs['values']];
    $save=static fn($d)=>hs_call($admin,'sales_costs_save',$d);
    hs_denied(403,fn()=>hs_call($buyer,'sales_costs_save',$expense),'No buyer cost writes');
    hs_denied(409,fn()=>$save(['source_revision'=>0]+$expense),'Order must still be current');
    $bad=$expense;$bad['values']['shipping_credit']=501;
    hs_denied(0,fn()=>$save($bad),'No credit above confirmed amount');
    $save($expense);
    hs_denied(409,fn()=>$save($expense),'Stale expenses rejected');
    $actual=$read()['current'];
    hs_check(!$actual['estimated']&&$actual['profit']===5557&&$actual['fees']===400,'Actual fee replaces estimate and incremental costs apply once');
    $plan=['id'=>$product,'revision'=>0,'source_revision'=>$entry['revision'],'values'=>['lead'=>60,'build'=>30,'capacity'=>1]+$entry['plan']['values']];
    hs_denied(403,fn()=>hs_call($buyer,'sales_plan',$plan),'No buyer planning');
    $bad=$plan;$bad['values']['target']=10000;
    hs_denied(0,fn()=>hs_call($admin,'sales_plan',$bad),'Reject impossible target');
    hs_call($admin,'sales_plan',$plan);
    hs_denied(409,fn()=>hs_call($admin,'sales_plan',$plan),'Check stale planning edits');
    $r=$read()['products'][0];$f=$r['forecast'];$p=$r['pricing'];
    hs_check($f['free']===6&&$f['lead']===90&&$f['point']===7&&$f['reorder']===3&&$f['shortfall']===2,'Lead, build and safety days plus supplier shortfall');
    hs_check($p['unit']===7723&&$p['target']>$p['floor']&&$p['bps']!==null&&$r['price']===14900,'Batch pricing does not change the listing');
    $a=hs_id(16701);$b=hs_id(16702);
    $lines=[['product_id'=>$a,'kind'=>'kit','quantity'=>1,'unit_price_cents'=>1000],['product_id'=>$b,'kind'=>'accessory','quantity'=>2,'unit_price_cents'=>500]];
    $mix=['snapshot_json'=>json_encode(['items'=>$lines]),'payment_status'=>'paid','dispute_status'=>'','total_cents'=>2300,'tax_cents'=>100,'shipping_cents'=>200,
        'refunded_cents'=>403,'expense'=>json_encode(['fees'=>51,'unit_costs'=>[$a=>200,$b=>150],'postage'=>180,'shipping_credit'=>70,'tax_credit'=>30])]+$row;
    $serial=vp3_hardware_owned_instance_id_v1($id,vp3_hardware_store_order_line_id_v2($id,1),1);
    $parts=vp3_store_sale_v7($mix,[],[['unit_id'=>$serial,'amount'=>303]],[],[]);
    hs_check($parts[$a]['credits']===0&&$parts[$b]['credits']===303,'Item credit applies only once to the specified component');
    foreach(['net'=>1697,'shipping'=>130,'tax'=>70,'goods'=>500,'fees'=>51,'postage'=>180,'profit'=>1096] as $metric=>$n)
        hs_check(array_sum(array_column($parts,$metric))===$n,'Mixed order cent reconciliation for '.$metric);
    $all=vp3_store_sale_v7($mix,[],[],[],[]);
    hs_check($all[$a]['credits']===152&&$all[$b]['credits']===151,'Deterministic residual cent in order-wide credit');
    $mix['expense']=null;
    hs_check(vp3_store_finish_metrics_v7(vp3_store_sale_v7($mix,[],[],[],[])[$a])['profit']===null,'Incomplete costs never imply profit');
    hs_check(vp3_store_signal_v7($pdo,$buyer)===null,'Never show private notices to customers');
    $pdo->beginTransaction();
    try{
        $pdo->prepare('UPDATE vp3_hardware_store_payments_v1 SET livemode=0 WHERE order_id=?')->execute([$id]);
        hs_check(vp3_store_signal_v7($pdo,$admin)===null,'No test order business notices');
        $pdo->prepare('UPDATE vp3_hardware_store_payments_v1 SET livemode=1 WHERE order_id=?')->execute([$id]);
        $alert=vp3_store_signal_v7($pdo,$admin);
        hs_check($alert&&$alert['reason']==='supply'&&str_contains($alert['text'],'hardware_product_id='.$product),'Published stock alert links to the product');
        vp3_store_signal_record_v7($pdo,$admin['id'],$alert);
        hs_check(vp3_store_signal_v7($pdo,$admin)===null,'Daily notice limit');
        $pdo->exec('UPDATE vp3_store_signals_v7 SET sent_at=sent_at-86401');
        hs_check(vp3_store_signal_v7($pdo,$admin)===null,'One week per product and topic');
        $pdo->exec('UPDATE vp3_store_signals_v7 SET sent_at=sent_at-604800');
        hs_check(vp3_store_signal_v7($pdo,$admin)['reason']==='supply','Persistent shortage can return next week');
        vp3_store_notifications_v6($pdo,$admin,['revision'=>0,'enabled'=>false],true);
        hs_check(vp3_store_signal_v7($pdo,$admin)===null,'Disabled Store notifications suppress business alerts');
    }finally{$pdo->rollBack();}
    $r['current']['profit']=-1;$r['current']['margin']=-0.1;$r['previous']['margin']=10.0;
    $flags=vp3_store_warnings_v7($r);
    hs_check(isset($flags['margin'],$flags['loss']),'Loss and falling margin detected together');
    $r['current']['profit']=500;$r['current']['margin']=31.1;$r['current']['sold']=4;
    hs_check(isset(vp3_store_warnings_v7($r)['growth']),'Profitable growth meets margin threshold');
    $today=intdiv(time(),86400)*86400;
    $evidence=static fn(int $offset,int $qty)=>['availability'=>'in_stock','stock_quantity'=>$qty,'checked_at'=>gmdate('Y-m-d',$today+$offset*86400)];
    $source=['stock_on_hand'=>21,'stock_reserved'=>7,'details_json'=>json_encode(['supplier_offers'=>[$evidence(-31,999),$evidence(1,888),$evidence(-2,5),$evidence(-1,8)]])];
    $profile=['values'=>['lead'=>7,'build'=>0]+vp3_store_plan_defaults_v7()];
    $outlook=vp3_store_forecast_v7($source,$profile,30,50,$today);
    hs_check($outlook['days']===14&&$outlook['reorder']===30&&$outlook['supply']['capacity']===8&&$outlook['shortfall']===22,'Exclude reservations and stale or future supply without adding overlapping distributor stock');
    $empty=vp3_store_forecast_v7(['stock_on_hand'=>null]+$source,$profile,0,0,$today);
    hs_check($empty['days']===null&&$empty['stockout']===null&&$empty['reorder']===0,'Unknown counts and zero sales do not invent a runout date');
    $profit=static fn(int $n)=>($n-intdiv($n*290+5000,10000)-30-1200)*10000;
    $floor=vp3_store_floor_v7(1200,290,30,3000);
    hs_check($profit($floor)>=$floor*3000&&$profit($floor-1)<($floor-1)*3000,'Target is attainable and cent-minimal');
    $inputs=['unit'=>1200,'bps'=>290,'fixed'=>30]+vp3_store_plan_defaults_v7();
    $price=static fn($f)=>vp3_store_price_v7($inputs,[],vp3_store_metrics_v7(),$f,3000);
    $slower=['reorder'=>0]+$outlook;
    hs_check($price($slower)['suggested']===$floor&&$price(['volume'=>70]+$slower)['suggested']===3000,'Declining demand supports a lower test price and growing demand holds');
    hs_check($price($outlook)['suggested']===3000,'Avoid markdowns while constrained');
    hs_check(vp3_store_floor_v7(1200,9900,0,500)===null&&vp3_store_floor_v7(99999999,100,0,100)===null,'No suggestion outside allowed bounds');
    echo 'HARDWARE_SALES_V7=PASS checks='.($GLOBALS['checks']-$before).PHP_EOL;
})();
