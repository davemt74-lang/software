<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-store-payments-v1.php';
require_once __DIR__.'/hardware-storefront-v6.php';

/**
 * Reuse the store validators on an ephemeral order. No provider client, customer
 * account, inventory reservation, message, real signing key or database write.
 */
function vp3_store_rehearse_v1(PDO $pdo,array $product,array $settings,array $graph):array
{
    $country=$settings['allowed_countries'][0]??'';
    if(!$country||$settings['shipping_cents']===null||$settings['tax_mode']==='unconfigured')
        throw new RuntimeException('Set a destination, freight and tax handling first.');
    $row=$graph[$product['id']]??null;
    if(!$row||$row['status']!=='published'||(int)$row['revision']!==$product['revision']||!$product['available_quantity'])
        throw new RuntimeException('The listing changed. Run the test again.');
    $id=vp3_hardware_store_uuid_v1();
    $line=vp3_hardware_store_line_snapshot_v2($pdo,$row,1,null,$graph);
    if(!$line['kit_contents_ready'])throw new RuntimeException('Review the required kit components.');
    $line['order_line_id']=vp3_hardware_store_order_line_id_v2($id,0);
    $subtotal=$line['line_total_cents'];
    $freight=vp3_store_freight_v6($settings,$country,[$line],$subtotal);
    if($subtotal+$freight>VP3_HARDWARE_STORE_MAX_TOTAL_V1)throw new RuntimeException('Review the price and shipping total.');
    $address=['country'=>$country,'line1'=>'1 Example Street','postal_code'=>'00000'];
    $order=['id'=>$id,'kind'=>'test','owner_user_id'=>0,'email'=>'checkout@example.invalid',
        'shipping_json'=>vp3_hardware_store_json_v1($address),'subtotal_cents'=>$subtotal,
        'shipping_cents'=>$freight,'currency'=>$settings['currency'],
        'snapshot_json'=>vp3_hardware_store_json_v1(['checkout_kind'=>'test','items'=>[$line],'settings'=>$settings])];
    $params=vp3_hardware_store_checkout_parameters_v1($order,$settings,time()+3600);
    $attempt=['request_json'=>vp3_hardware_store_json_v1($params),'livemode'=>0,'session_id'=>'cs_test_rehearsal'];
    $automatic=$params['automatic_tax']['enabled'];
    $tax=$automatic?1:0; // A synthetic cent exercises the automatic-tax branch. Never a quote.
    $total=$subtotal+$freight+$tax;
    $session=['id'=>$attempt['session_id'],'object'=>'checkout.session','mode'=>$params['mode'],'livemode'=>false,
        'metadata'=>$params['metadata'],'client_reference_id'=>$params['client_reference_id'],'payment_intent'=>'pi_rehearsal',
        'amount_subtotal'=>$subtotal,'currency'=>$row['currency'],'amount_total'=>$total,'status'=>'complete','payment_status'=>'paid',
        'automatic_tax'=>['enabled'=>$automatic,'status'=>'complete'],'shipping_details'=>['name'=>'Example','address'=>$address],
        'total_details'=>['amount_shipping'=>$params['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount'],
            'amount_discount'=>0,'amount_tax'=>$tax]];
    $raw=vp3_hardware_store_json_v1($session);$key=random_bytes(32);$t=time();
    $header='t='.$t.',v1='.hash_hmac('sha256',$t.'.'.$raw,$key);
    if(!vp3_store_signature_matches_v1($raw,$header,$key)||vp3_store_signature_matches_v1($raw.' ',$header,$key))
        throw new RuntimeException('Check webhook signature verification.');
    $item=$params['line_items'][0];$price=$item['price_data'];
    $lines=['data'=>[['quantity'=>$item['quantity'],'amount_subtotal'=>$price['unit_amount']*$item['quantity'],
        'price'=>['product'=>$price['product_data'],'currency'=>$price['currency'],'unit_amount'=>$price['unit_amount']]]]];
    $proof=vp3_hardware_store_paid_proof_v1($order,$attempt,$session,$lines);
    $rejected=false;
    try{vp3_hardware_store_paid_proof_v1($order,$attempt,['amount_total'=>$total+1]+$session,$lines);}
    catch(RuntimeException $e){$rejected=$e->getCode()===409;}
    if(!$rejected)throw new RuntimeException('The amount mismatch check failed.');
    $charge=['id'=>'ch_rehearsal','object'=>'charge','amount'=>$total,'amount_refunded'=>0,'currency'=>$row['currency'],
        'payment_intent'=>'pi_rehearsal','paid'=>true,'captured'=>true,'disputed'=>false,'livemode'=>false];
    $intent=['id'=>'pi_rehearsal','object'=>'payment_intent','currency'=>$row['currency'],'amount_received'=>$total,
        'status'=>'succeeded','livemode'=>false,'metadata'=>$params['payment_intent_data']['metadata'],'latest_charge'=>$charge];
    $payment=vp3_hardware_store_charge_proof_v1($order,$attempt,$proof,static fn()=>$intent);
    $pieces=vp3_store_pieces_v6($order);
    [, $boxes]=vp3_store_pack_v6($order,[['tracking'=>'EXAMPLE','units'=>array_keys($pieces)]]);
    $package=['id'=>'sample','tracking'=>$boxes[0]['number'],'delivered_at'=>$t];
    $receipt=vp3_store_receipt_v1($order+['fulfillment_status'=>'completed'],[$package],gmdate('c',$t),
        ['sample'=>['response'=>'received','at'=>gmdate('c',$t),'note'=>'']]);
    if(count($boxes[0]['contents'])!==1||$receipt['shipments'][0]['response']!=='received'
        ||!$receipt['shipments'][0]['store_confirmed']||$payment['total_cents']!==$total)
        throw new RuntimeException('Review the shipment and receipt.');
    return ['sku'=>$line['sku'],'country'=>$country,'subtotal'=>$subtotal,'shipping'=>$freight,'tax_mode'=>$settings['tax_mode']];
}

/** Correlate recorded provider evidence to this mode and credential, not a browser return. */
function vp3_store_payment_health_v1(PDO $pdo):array
{
    $config=vp3_hardware_store_payment_config_v1();
    $health=['mode'=>!$config['key']?'unconfigured':($config['live']?'live':'test'),
        'configured'=>vp3_hardware_store_payment_ready_v1()&&vp3_hardware_store_payment_ready_schema_v1($pdo),
        'payment_at'=>null,'webhook_at'=>null,'fresh'=>false,'review'=>0,'unconfirmed'=>0,'historic_tests'=>0];
    if(!vp3_hardware_store_payment_ready_schema_v1($pdo))return $health;
    $health['historic_tests']=(int)$pdo->query("SELECT COUNT(*) FROM vp3_hardware_store_payments_v1 p
        JOIN vp3_hardware_store_orders_v1 o ON o.id=p.order_id WHERE p.livemode=0 AND o.kind='purchase' AND o.paid_at IS NOT NULL")->fetchColumn();
    $health['review']=(int)$pdo->query("SELECT COUNT(*) FROM vp3_hardware_store_orders_v1
        WHERE kind='purchase' AND payment_status='review_required'")->fetchColumn();
    if(!$health['configured'])return $health;
    $args=[(int)$config['live'],hash('sha256',$config['key'])];
    $q=$pdo->prepare("SELECT MAX(e.created_at) AS paid,MAX(w.created_at) AS hooked
        FROM vp3_hardware_store_payments_v1 p
        JOIN vp3_hardware_store_events_v1 e ON e.order_id=p.order_id AND e.event_type='payment_verified'
        LEFT JOIN vp3_hardware_store_webhooks_v1 w ON w.order_id=p.order_id
            AND w.event_type IN ('checkout.session.completed','checkout.session.async_payment_succeeded')
        WHERE p.livemode=? AND p.credential_sha256=?");
    $q->execute($args);$result=$q->fetch(PDO::FETCH_ASSOC);
    if($result['paid'])$health['payment_at']=gmdate('c',(int)$result['paid']);
    if($result['hooked']){
        $health['webhook_at']=gmdate('c',(int)$result['hooked']);
        $health['fresh']=(int)$result['hooked']>=time()-30*86400;
    }
    $q=$pdo->prepare("SELECT COUNT(*) FROM vp3_hardware_store_payments_v1 p JOIN vp3_hardware_store_orders_v1 o ON o.id=p.order_id
        WHERE p.livemode=? AND p.credential_sha256=? AND o.paid_at BETWEEN ? AND ?
        AND NOT EXISTS(SELECT 1 FROM vp3_hardware_store_webhooks_v1 w WHERE w.order_id=o.id
            AND w.event_type IN ('checkout.session.completed','checkout.session.async_payment_succeeded'))");
    $q->execute([...$args,time()-30*86400,time()-900]);$health['unconfirmed']=(int)$q->fetchColumn();
    return $health;
}

function vp3_store_readiness_v1(PDO $pdo,array $user):array
{
    vp3_hardware_store_scope_v1($pdo,$user,true);
    $settings=vp3_hardware_store_settings_v1($pdo);
    $catalog=vp3_hardware_store_catalog_v1($pdo,true);
    $launch=vp3_store_launch_v1($pdo,$catalog);
    $health=vp3_store_payment_health_v1($pdo);
    $public=vp3_shop_live_v6($pdo);
    $issues=vp3_store_open_deliveries_v1($pdo);
    $checks=array_column(array_merge($launch['kits'],$launch['manufactured'],$launch['components']),null,'id');
    $listings=[];$examples=[];$blockers=$launch['settings'];$warnings=[];$ready=0;
    if((int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_store_products_v1')->fetchColumn()>count($catalog))
        $blockers[]='Catalog exceeds the 300 listing preview. Review all products before launch.';
    foreach($catalog as $p){
        if($p['status']==='archived')continue;
        $id=$p['id'];$needs=$checks[$id]['needs']??['Review product type'];
        if($p['currency']!==$settings['currency'])$needs[]='Match the store currency';
        if($p['image_url']&&(!filter_var($p['image_url'],FILTER_VALIDATE_URL)||parse_url($p['image_url'],PHP_URL_SCHEME)!=='https'||parse_url($p['image_url'],PHP_URL_USER)!==null))
            $needs[]='Use a public HTTPS product photo';
        $action=$p['purchase']['action'];
        $selling=$p['status']==='published'&&$p['availability']==='in_stock';
        if($selling&&$action==='buy'){
            foreach($settings['allowed_countries'] as $country){
                $freight=vp3_store_freight_v6($settings,$country,[['quantity'=>1]],$p['price_cents']);
                if($freight===null||$p['price_cents']+$freight>VP3_HARDWARE_STORE_MAX_TOTAL_V1)$needs[]='Review shipping to '.$country;
            }
            $examples[$p['kind']]??=$p;
            if(!$needs){$ready++;$examples[$p['kind']]=$p;}
        }
        $listings[]=['id'=>$id,'title'=>$p['title'],'sku'=>$p['sku'],'kind'=>$p['kind'],'action'=>$action,
            'status'=>$p['status'],'stock'=>$p['available_quantity'],'needs'=>$needs,'blocking'=>$selling&&(bool)$needs];
    }
    $failed=count(array_filter($listings,static fn($p)=>$p['blocking']));
    if(!$ready)$blockers[]='Prepare at least one published, stocked product for checkout.';
    if($failed)$blockers[]='Fix the highlighted in-stock listings or take them off sale.';
    $rehearsals=[];$graph=vp3_hardware_store_product_graph_v2($pdo,array_column($examples,'id'));
    foreach($examples as $product){
        try{$rehearsals[]=vp3_store_rehearse_v1($pdo,$product,$settings,$graph);}
        catch(Throwable $e){$blockers[]='Recheck '.$product['sku'].' pricing, parts, shipping, tax and receipt validation.';}
    }
    if(!$rehearsals)$blockers[]='Run a successful checkout rehearsal before launch.';
    if($health['mode']==='test')$blockers[]='Test payments are active. Switch to live credentials only after validation.';
    if($health['configured']&&!$health['fresh'])$blockers[]=$health['webhook_at']?
        'The latest verified checkout webhook is over 30 days old. Verify the endpoint again.':
        'No verified checkout webhook for the current payment key. Check the endpoint and complete a controlled checkout.';
    if($health['unconfirmed'])$blockers[]='Review '.$health['unconfirmed'].' recent paid orders without a completion webhook after 15 minutes.';
    if($health['review'])$blockers[]='Review '.$health['review'].' flagged payments in Manage orders.';
    if($launch['overdue'])$blockers[]='Reconcile '.$launch['overdue'].' expired inventory holds.';
    if($health['historic_tests'])$warnings[]='Reconcile physical counts for '.$health['historic_tests'].' older test purchases. No inventory was adjusted.';
    if($issues['count'])$warnings[]='Review the outstanding customer delivery reports.';
    if(!$public)$warnings[]='Public storefront is closed. Open it in Settings only when you are ready.';
    return ['checked_at'=>gmdate('c'),'public'=>$public,'health'=>$health,'deliveries'=>$issues,'listings'=>$listings,
        'ready_listings'=>$ready,'rehearsals'=>$rehearsals,'test_receipt'=>$launch['test_receipt'],'overdue'=>$launch['overdue'],
        'blockers'=>array_values(array_unique($blockers)),'warnings'=>$warnings];
}
