<?php
declare(strict_types=1);

/** Derive customer actions from the same visible data at each Store entry point. */
function vp3_store_purchase_state_v1(array $item): array
{
    if($item['status']!=='published'||$item['availability']==='coming_soon')
        return ['action'=>'unavailable','reason'=>'This listing is not open for orders.'];
    if(!$item['kit_contents_ready'])return ['action'=>'unavailable','reason'=>'Required kit contents need review.'];
    if(!$item['ready']||$item['availability']!=='in_stock'||!($item['price_cents']>0))
        return ['action'=>'quote','reason'=>'Confirm price and readiness with the Store.'];
    if(!($item['available_quantity']>0))
        return ['action'=>'quote','reason'=>'No confirmed stock. Request a quote for availability.'];
    return ['action'=>'buy','reason'=>''];
}

function vp3_store_kit_options_v1(PDO $pdo):array
{
    $rows=$pdo->query("SELECT * FROM vp3_hardware_store_products_v1 WHERE status='published' AND kind='kit' ORDER BY title,id LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
    $options=[];
    $rank=['unavailable'=>0,'quote'=>1,'buy'=>2];
    $graph=vp3_hardware_store_product_graph_v2($pdo,array_column($rows,'id'));
    foreach($rows as $row){
        $id=$row['kit_id'];
        $state=vp3_hardware_store_product_view_v1($row,false,$pdo,1,$graph)['purchase'];
        if(!isset($options[$id])||$rank[$options[$id]['action']]<$rank[$state['action']])$options[$id]=$state;
    }
    return $options;
}

/** Resolve only the signed-in purchaser's verified order. Never return a different unit as a fallback. */
function vp3_store_order_units_v1(PDO $pdo,array $user,string $id):array
{
    require_once __DIR__.'/hardware-owned-v1.php';
    $user=vp3_hardware_owned_scope_v1($pdo,$user);
    $order=vp3_hardware_store_order_row_v1($pdo,$id);
    if((int)$order['owner_user_id']!==(int)$user['id']||$order['kind']!=='purchase'||$order['payment_status']!=='paid')
        throw new RuntimeException('Purchased hardware unavailable.',404);
    vp3_hardware_owned_register_order_v1($pdo,$id);
    $q=$pdo->prepare('SELECT id,name,unit_ordinal FROM vp3_hardware_owned_units_v1 WHERE order_id=? AND owner_user_id=? ORDER BY order_line_id,unit_ordinal');
    $q->execute([$id,(int)$user['id']]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_store_order_page_v1(PDO $pdo,array $user,array $input):array
{
    vp3_hardware_store_fields_v1($input,['admin','search','page','tests']);
    $admin=$input['admin']??false;
    if(!is_bool($admin))throw new InvalidArgumentException('Choose a valid view.');
    if($admin)vp3_hardware_store_scope_v1($pdo,$user,true);
    $page=vp3_hardware_store_int_v1($input['page']??0,0,100000,'page');
    $term=vp3_hardware_text_v1($input['search']??'',100);
    $where=$admin?[]:['owner_user_id=?'];$args=$admin?[]:[(int)$user['id']];
    $where[]=vp3_store_history_filter_v1($pdo,($input['tests']??false)===true);
    if($term!==''){
        $filter=[];
        foreach(['id','email','tracking_number','payment_status','fulfillment_status','kind'] as $column){
            $filter[]="$column LIKE ? ESCAPE '!'";
            $args[]='%'.strtr($term,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        }
        $where[]='('.implode(' OR ',$filter).')';
    }
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_store_orders_v1'.($where?' WHERE '.implode(' AND ',$where):'').
        ' ORDER BY created_at DESC,id DESC LIMIT 26 OFFSET '.($page*25));
    $q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    return ['more'=>count($rows)>25,'page'=>$page,'orders'=>array_map(static fn($r)=>vp3_hardware_store_order_view_v1($pdo,$r),array_slice($rows,0,25))];
}

function vp3_store_launch_v1(PDO $pdo,array $catalog):array
{
    $settings=vp3_hardware_store_settings_v1($pdo);
    $global=[];
    if(!$settings['checkout_enabled'])$global[]='Enable checkout after testing';
    if($settings['shipping_cents']===null||!$settings['allowed_countries'])$global[]='Set delivery destinations and shipping';
    if($settings['tax_mode']==='unconfigured')$global[]='Choose tax handling';
    if(trim($settings['terms'])==='')$global[]='Add purchase terms';
    if(!function_exists('vp3_hardware_store_payment_ready_v1')||!vp3_hardware_store_payment_ready_v1()
        ||(function_exists('vp3_hardware_store_payment_ready_schema_v1')&&!vp3_hardware_store_payment_ready_schema_v1($pdo)))$global[]='Configure payment and webhook verification';
    $checks=[];$manufactured=[];$components=[];$profiles=vp3_hardware_catalog_v1();
    foreach($catalog as $p){
        if($p['status']==='archived')continue;
        if($p['kind']==='accessory'){
            $needs=[];
            if($p['status']!=='published')$needs[]='Review visibility';
            if(!$p['ready']||$p['availability']!=='in_stock')$needs[]='Review sale status';
            if(!trim($p['description']))$needs[]='Add product description';
            if(!$p['image_url'])$needs[]='Add product photo';
            if(!$p['price_cents'])$needs[]='Set retail price';
            if(!$p['available_quantity'])$needs[]='Count individual components';
            $components[]=['id'=>$p['id'],'title'=>$p['title'],'needs'=>$needs,'stock'=>$p['available_quantity']];
            continue;
        }
        if($p['kind']==='manufactured'&&$p['status']!=='archived'){
            $needs=[];
            if($p['status']!=='published')$needs[]='Review visibility';
            if(!$p['ready']||$p['availability']!=='in_stock')$needs[]='Review sale status';
            if(!$p['bom'])$needs[]='List the included parts';
            if(!trim($p['hardware_revision']))$needs[]='Identify hardware revision';
            if(!trim($p['description']))$needs[]='Add product description';
            if(!$p['image_url'])$needs[]='Add product photo';
            if(!$p['price_cents'])$needs[]='Set retail price';
            if(!$p['available_quantity'])$needs[]='Check finished stock';
            if(isset($p['production_count'])&&(!$p['production_count']||$p['stock_on_hand']>$p['production_count']))$needs[]='Review production and transfer inspected units';
            $manufactured[]=['id'=>$p['id'],'title'=>$p['title'],'needs'=>$needs,'stock'=>$p['available_quantity'],
                'released'=>$p['production_count']??null,'revision'=>$p['hardware_revision']];
            continue;
        }
        if($p['kind']!=='kit'||$p['status']==='archived')continue;
        $needs=[];
        if($p['status']!=='published')$needs[]='Review visibility';
        if(!$p['ready']||$p['availability']!=='in_stock')$needs[]='Review sale status';
        if(!trim($p['description']))$needs[]='Add kit description';
        if(!$p['kit_contents_ready'])$needs[]='Resolve required parts';
        if(!trim($p['hardware_revision']))$needs[]='Identify hardware revision';
        if(!$p['image_url'])$needs[]='Add product photo';
        if(!$p['price_cents'])$needs[]='Set retail price';
        if(!$p['available_quantity'])$needs[]='Count packed kits';
        $kit=array_column($profiles['kits'],null,'id')[$p['kit_id']]??null;
        $profile=$kit?($profiles['sdk_profiles'][$kit['sdk_profile']]??[]):[];
        $checks[]=['id'=>$p['id'],'title'=>$p['title'],'needs'=>$needs,'stock'=>$p['available_quantity'],
            'sdk'=>$profile['version']??'Development kit · no released SDK'];
    }
    $proof=null;
    if(function_exists('vp3_hardware_store_payment_ready_schema_v1')&&vp3_hardware_store_payment_ready_schema_v1($pdo)){
        $proof=$pdo->query("SELECT MAX(e.created_at) FROM vp3_hardware_store_events_v1 e JOIN vp3_hardware_store_payments_v1 p ON p.order_id=e.order_id WHERE e.event_type='payment_verified' AND p.livemode=0")->fetchColumn();
    }
    $overdue=(int)$pdo->query("SELECT COUNT(*) FROM vp3_hardware_store_orders_v1 WHERE ".vp3_store_hold_filter_v1())->fetchColumn();
    return ['settings'=>$global,'kits'=>$checks,'manufactured'=>$manufactured,'components'=>$components,'overdue'=>$overdue,'test_receipt'=>$proof?gmdate('c',(int)$proof):null];
}

function vp3_store_hold_filter_v1(bool $includeTests=false):string
{
    $kind=$includeTests?"(kind='test' OR (kind='purchase' AND stock_reserved=1))":"kind='purchase' AND stock_reserved=1";
    return $kind." AND stock_released=0 AND hold_expires_at>0 AND hold_expires_at<=".time().
        " AND payment_status IN ('unpaid','pending') AND fulfillment_status='awaiting_payment'";
}

/** One bounded sweep. Never create a provider session, infer expiry, or wait for a network request under a lock. */
function vp3_store_reservations_v1(PDO $pdo,?callable $transport=null,int $limit=10):array
{
    require_once __DIR__.'/hardware-store-payments-v1.php';
    if($pdo->inTransaction()||!vp3_hardware_store_payment_ready_schema_v1($pdo))throw new RuntimeException('Payment records unavailable.',503);
    $transport??='billing_stripe_request';
    $ids=$pdo->query('SELECT id FROM vp3_hardware_store_orders_v1 WHERE '.vp3_store_hold_filter_v1(true).
        ' ORDER BY updated_at,hold_expires_at,id LIMIT '.max(1,min($limit,25)))->fetchAll(PDO::FETCH_COLUMN);
    $results=[];
    foreach($ids as $id){
        try{
            $state=vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$id){
                $row=vp3_hardware_store_order_row_v1($pdo,$id,true);
                $q=$pdo->prepare('SELECT id FROM vp3_hardware_store_orders_v1 WHERE id=? AND '.vp3_store_hold_filter_v1(true));
                $q->execute([$id]);if(!$q->fetchColumn())return 'unchanged';
                $attempt=vp3_hardware_store_payment_row_v1($pdo,$id);
                if($attempt)return [$row,$attempt];
                if($row['payment_status']!=='unpaid'||$row['stripe_session_id']||$row['stripe_payment_id']||$row['paid_at'])return 'review';
                vp3_hardware_store_release_stock_v1($pdo,$row,'reservation_elapsed');
                $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET fulfillment_status='cancelled',payment_status='expired',revision=revision+1,updated_at=? WHERE id=?")->execute([time(),$id]);
                vp3_hardware_store_event_v1($pdo,$id,null,'reservation_elapsed');
                return 'released';
            });
            if(is_array($state)){
                [$row,$attempt]=$state;
                if(!$attempt['session_id']||!vp3_hardware_store_payment_ready_v1()||
                   !hash_equals($attempt['credential_sha256'],hash('sha256',vp3_hardware_store_payment_config_v1()['key'])))throw new RuntimeException();
                $session=$transport('GET','checkout/sessions/'.rawurlencode($attempt['session_id']),[],'');
                if(($session['payment_status']??'')!=='paid'&&!(($session['status']??'')==='expired'&&($session['payment_status']??'')==='unpaid'))throw new RuntimeException();
                vp3_hardware_store_reconcile_session_v1($pdo,$row,$attempt,$session,$transport);
                $live=vp3_hardware_store_order_row_v1($pdo,$id);
                $state=match($live['payment_status']){'expired'=>'released','paid'=>'paid',default=>'review'};
            }
            $results[$id]=$state;
        }catch(Throwable){$results[$id]='review';}
        // Rotate uncertain results to the back of the queue. Never clear the reservation.
        if($results[$id]==='review')$pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET updated_at=? WHERE id=? AND '.vp3_store_hold_filter_v1(true))->execute([time(),$id]);
    }
    return $results;
}
