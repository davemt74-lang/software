<?php
declare(strict_types=1);

/** The original request remains immutable. A review transition invalidates previous prices. */
function vp3_store_current_offer_v1(PDO $pdo,array $quote):?array
{
    if(!in_array($quote['fulfillment_status'],['quoted','accepted'],true))return null;
    $q=$pdo->prepare("SELECT detail_json FROM vp3_hardware_store_events_v1 WHERE order_id=? AND event_type IN ('offer_sent','offer_accepted') ORDER BY event_sequence DESC LIMIT 1");
    $q->execute([$quote['id']]);$body=$q->fetchColumn();
    if(!$body)return null;
    $offer=json_decode($body,true,24,JSON_THROW_ON_ERROR);
    return ($offer['version']??0)===(int)$quote['revision']?$offer:null;
}

/** Check each frozen line, including the attached build revision. Services are part of the
 * quoted package and never create a second inventory unit or a second payment request. */
function vp3_store_offer_review_v1(PDO $pdo,array $quote,array $terms):array
{
    $snapshot=json_decode($quote['snapshot_json'],true,40,JSON_THROW_ON_ERROR);
    $settings=vp3_hardware_store_settings_v1($pdo,true);
    if(!$settings['checkout_enabled']||$settings['shipping_cents']===null||$settings['tax_mode']==='unconfigured'||
        !$settings['allowed_countries']||trim($settings['terms'])===''||!function_exists('vp3_hardware_store_payment_ready_v1')||
        !vp3_hardware_store_payment_ready_v1()||(function_exists('vp3_hardware_store_payment_ready_schema_v1')&&!vp3_hardware_store_payment_ready_schema_v1($pdo)))
        throw new RuntimeException('Finish Store checkout configuration before issuing or accepting a payable quote.',409);
    $lines=$snapshot['items'];
    if($snapshot['build']??null){
        if($lines)throw new RuntimeException('Review the separate cart and custom build as individual requests.',409);
        $lines=[['build'=>$snapshot['build'],'product_id'=>vp3_hardware_id_v1($terms['product_id']??null),'quantity'=>1]];
    }
    if(!$lines)throw new RuntimeException('No items on this quote.',409);
    $graph=vp3_hardware_store_product_graph_v2($pdo,array_column($lines,'product_id'),true);
    $items=[];$counts=[];$subtotal=0;$owner=['id'=>(int)$quote['owner_user_id']];
    foreach($lines as $line){
        $id=$line['product_id'];$product=$graph[$id]??null;
        $qty=vp3_hardware_store_int_v1($line['quantity'],1,99,'quantity');
        $counts[$id]=($counts[$id]??0)+$qty;
        if(!$product||$product['status']!=='published'||!$product['ready']||$product['availability']==='coming_soon'||
            $product['currency']!==$settings['currency']||$product['price_cents']<1||
            (int)$product['stock_on_hand']-(int)$product['stock_reserved']<$counts[$id])
            throw new RuntimeException('A quoted product needs current price, availability or stock review.',409);
        $build=$line['build']??null;
        if($build){
            $fresh=vp3_hardware_store_build_v1($pdo,$owner,$build['id'],(int)$build['revision'],true);
            if($fresh['draft']!==$build['draft']||!in_array($product['kind'],['kit','manufactured'],true)
                ||($product['kind']==='kit'&&$fresh['kit_id']!==$product['kit_id']))
                throw new RuntimeException('Choose a matching kit or a reviewed custom product.',409);
        }
        $item=vp3_hardware_store_line_snapshot_v2($pdo,$product,$qty,$build,$graph);
        if(!$item['kit_contents_ready'])throw new RuntimeException('Required kit parts need review.',409);
        $item['base_price_cents']=$item['unit_price_cents'];
        $item['service_cents']=$terms['service_cents'];
        $item['unit_price_cents']+=$terms['service_cents'];
        $item['line_total_cents']=$item['unit_price_cents']*$qty;
        $subtotal+=$item['line_total_cents'];$items[]=$item;
    }
    $dest=json_decode($quote['shipping_json'],true,16,JSON_THROW_ON_ERROR)['country']??'';
    if(!empty($settings['rates'])&&!in_array($dest,$settings['allowed_countries'],true))throw new RuntimeException('A destination is needed for a delivery quote.',409);
    $settings['shipping_cents']=vp3_store_freight_v6($settings,$dest,$items,$subtotal);
    $total=$subtotal+(int)$settings['shipping_cents'];
    if($total>VP3_HARDWARE_STORE_MAX_TOTAL_V1)throw new RuntimeException('This order exceeds the Store limit.',409);
    $review=['items'=>$items,'settings'=>$settings,'settings_revision'=>$settings['revision'],'terms'=>$settings['terms'],
        'tax_mode'=>$settings['tax_mode'],'currency'=>$settings['currency'],'subtotal_cents'=>$subtotal,
        'shipping_cents'=>$settings['shipping_cents'],'total_cents'=>$total,'offer'=>$terms];
    $review['checkout_kind']=vp3_store_checkout_kind_v1();
    $review['hash']=hash('sha256',vp3_hardware_store_json_v1([$quote['id'],$quote['request_sha256'],$review]));
    return $review;
}

function vp3_store_issue_offer_v1(PDO $pdo,array $user,array $input):array
{
    vp3_hardware_store_fields_v1($input,['id','expected_revision','product_id','service_cents','description','days']);
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$input){
        $admin=vp3_hardware_store_scope_v1($pdo,$user,true);
        $row=vp3_hardware_store_order_row_v1($pdo,vp3_hardware_id_v1($input['id']??null),true);
        if($row['kind']!=='quote'||!in_array($row['fulfillment_status'],['reviewing','quoted'],true)||
            (int)$row['revision']!==($input['expected_revision']??null))throw new RuntimeException('Refresh the quote before making an offer.',409);
        $version=(int)$row['revision']+1;
        $terms=['quote_id'=>$row['id'],'version'=>$version,'product_id'=>empty($input['product_id'])?null:vp3_hardware_id_v1($input['product_id']),
            'service_cents'=>vp3_hardware_store_int_v1($input['service_cents']??0,0,99999999,'service amount'),
            'description'=>vp3_hardware_text_v1($input['description']??'',1200,true),
            'expires_at'=>time()+86400*vp3_hardware_store_int_v1($input['days']??7,1,90,'validity in days')];
        $review=vp3_store_offer_review_v1($pdo,$row,$terms);
        $brief=array_map(static fn($line)=>array_intersect_key($line,array_flip(['sku','title','quantity','base_price_cents','service_cents','line_total_cents','hardware_revision'])),$review['items']);
        $offer=$terms+['checkout_kind'=>$review['checkout_kind'],'items'=>$brief,'total_cents'=>$review['total_cents'],'shipping_cents'=>$review['shipping_cents'],
            'tax_mode'=>$review['tax_mode'],'terms'=>$review['terms'],'hash'=>$review['hash']];
        $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET fulfillment_status='quoted',revision=?,updated_at=? WHERE id=?")->execute([$version,time(),$row['id']]);
        vp3_hardware_store_event_v1($pdo,$row['id'],(int)$admin['id'],'offer_sent',$offer);
        return vp3_hardware_store_order_view_v1($pdo,vp3_hardware_store_order_row_v1($pdo,$row['id']));
    });
}

function vp3_store_accept_offer_v1(PDO $pdo,array $user,array $input):array
{
    vp3_hardware_store_fields_v1($input,['id','expected_revision','offer_hash','terms_accepted','shipping']);
    if(($input['terms_accepted']??null)!==true||!is_string($input['offer_hash']??null))throw new InvalidArgumentException('Review and accept the current offer.');
    $shipping=vp3_hardware_store_shipping_v1($input['shipping']??null);
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$input,$shipping){
        $live=vp3_hardware_store_scope_v1($pdo,$user);$owner=(int)$live['id'];
        $quote=vp3_hardware_store_order_row_v1($pdo,vp3_hardware_id_v1($input['id']??null),true);
        if((int)$quote['owner_user_id']!==$owner||$quote['kind']!=='quote')throw new RuntimeException('Quote unavailable.',404);
        $offer=vp3_store_current_offer_v1($pdo,$quote);
        if(!$offer||!hash_equals($offer['hash'],$input['offer_hash']))throw new RuntimeException('Offer changed. Review the latest terms.',409);
        if(isset($offer['purchase_id'])){
            $prior=vp3_hardware_store_order_row_v1($pdo,$offer['purchase_id']);
            if((int)$prior['owner_user_id']!==$owner||$prior['shipping_json']!==vp3_hardware_store_json_v1($shipping))
                throw new RuntimeException('Already accepted. Open the original purchase.',409);
            return $prior;
        }
        if($offer['expires_at']<=time()||$offer['version']!==($input['expected_revision']??null))
            throw new RuntimeException('Offer expired or changed. Request an updated review.',409);
        $terms=array_intersect_key($offer,array_flip(['quote_id','version','product_id','service_cents','description','expires_at']));
        $review=vp3_store_offer_review_v1($pdo,$quote,$terms);
        if(!empty($review['settings']['rates'])&&$shipping['country']!==(json_decode($quote['shipping_json'],true,16,JSON_THROW_ON_ERROR)['country']??null))throw new RuntimeException('Request a quote for the new destination.',409);
        if(!hash_equals($review['hash'],$offer['hash'])||!in_array($shipping['country'],$review['settings']['allowed_countries'],true))
            throw new RuntimeException('Product, price, terms or delivery changed. Request a new offer.',409);
        if($review['checkout_kind']==='test'){
            // A rehearsal cannot spend a customer's real offer, even on a lost response.
            $prior=vp3_hardware_store_prior_order_v1($pdo,$owner,vp3_hardware_store_uuid_v1(),$review['hash']);
            if($prior){
                if($prior['shipping_json']!==vp3_hardware_store_json_v1($shipping))throw new RuntimeException('Cancel the earlier test first.',409);
                return $prior;
            }
        }
        $q=$pdo->prepare("SELECT COUNT(*) FROM vp3_hardware_store_orders_v1 WHERE owner_user_id=? AND kind=? AND payment_status IN ('unpaid','pending') AND fulfillment_status<>'cancelled'");
        $q->execute([$owner,vp3_store_checkout_kind_v1()]);if((int)$q->fetchColumn()>=3)throw new RuntimeException('Finish an existing checkout first.',409);
        $purchase=vp3_store_reserve_v1($pdo,$owner,vp3_hardware_store_uuid_v1(),$review['hash'],$review,$shipping,$quote['email']);
        if($purchase['kind']==='test')return $purchase;
        $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET fulfillment_status='accepted',revision=revision+1,updated_at=? WHERE id=?")->execute([time(),$quote['id']]);
        vp3_hardware_store_event_v1($pdo,$quote['id'],$owner,'offer_accepted',['purchase_id'=>$purchase['id'],'hash'=>$review['hash'],'version'=>$offer['version']+1]);
        return $purchase;
    });
}
